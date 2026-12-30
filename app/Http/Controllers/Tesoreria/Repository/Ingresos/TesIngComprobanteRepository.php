<?php

namespace App\Http\Controllers\Tesoreria\Repository\Ingresos;

use App\Http\Controllers\Contabilidad\Repository\AsientoContableRepository;
use App\Http\Controllers\Contabilidad\Repository\PeriodosContablesRepository;
use App\Imports\ComprobantesArcaEmitidosLector;
use App\Models\Contabilidad\RazonCuentaContableEntity;
use App\Models\configuracion\RazonSocialModelo;
use App\Models\Tesoreria\Ingresos\TesIngClienteEntity;
use App\Models\Tesoreria\Ingresos\TesIngComprobanteEntity;
use App\Models\Tesoreria\Ingresos\TesIngImportacionEntity;
use App\Models\Tesoreria\Ingresos\TesIngImputacionEntity;
use App\Models\Tesoreria\Ingresos\TesIngNotaDebitoFacturaEntity;
use Exception;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Importación de comprobantes de venta desde ARCA (circuito de ingresos, README 5.1 y 9).
 *
 * `previsualizar()` no escribe nada. `confirmar()` vuelve a leer el archivo y a validar todo
 * (no confía en lo que devolvió la vista previa) y graba en una sola transacción: clientes nuevos,
 * comprobantes, la imputación de cada NC a su factura y el asiento de cada comprobante.
 *
 * Las NC necesitan la factura a la que aplican, que el export de ARCA no trae: llega en
 * `$asociaciones` = [fila => ref] con ref = id_comprobante | 'fila:N' ('fila:N' = una factura del
 * mismo archivo). Una NC puede repartirse entre varias facturas (R-00000712): entonces llega
 * [fila => [['ref' => ..., 'importe' => ...], ...]] con el monto que el usuario asigna a cada una.
 * Una ND llega con el mismo formato (R-00000762), pero su reparto es informativo: no toca saldos.
 */
class TesIngComprobanteRepository
{
    private const MONEDAS_PESOS = ['PES', '$', 'PESOS', 'ARS'];

    private $user;
    private $fechaActual;

    public function __construct(
        private AsientoContableRepository $asientos,
        private PeriodosContablesRepository $periodos,
        private ComprobantesArcaEmitidosLector $lector
    ) {
        $this->user = Auth::user();
        $this->fechaActual = Carbon::now('America/Argentina/Buenos_Aires');
    }

    public function previsualizar(string $ruta, $idRazon, array $asociaciones = []): array
    {
        return $this->analizar($ruta, $idRazon, $asociaciones);
    }

    public function confirmar(string $ruta, string $nombreArchivo, $idRazon, array $asociaciones): array
    {
        $analisis = $this->analizar($ruta, $idRazon, $asociaciones);

        if (!empty($analisis['errores'])) {
            throw new Exception(implode(' ', $analisis['errores']));
        }

        $validas = array_values(array_filter($analisis['filas'], fn($f) => $f['estado'] === 'OK'));
        if (empty($validas)) {
            throw new Exception('No hay comprobantes válidos para importar.');
        }

        return DB::transaction(function () use ($analisis, $validas, $ruta, $nombreArchivo, $idRazon) {
            $importacion = TesIngImportacionEntity::create([
                'id_razon' => $idRazon,
                'nombre_archivo' => $nombreArchivo,
                'hash_archivo' => hash_file('sha256', $ruta),
                'filas_total' => count($analisis['filas']),
                'filas_importadas' => count($validas),
                'filas_observadas' => count($analisis['filas']) - count($validas),
                'cod_usuario' => $this->user->cod_usuario,
                'fecha_registra' => $this->fechaActual,
            ]);

            $clientes = [];
            $idPorFila = [];

            // Primero las facturas, después las ND y al final las NC: una ND del mismo archivo puede
            // apuntar a una factura, y una NC a cualquiera de las dos.
            $orden = ['FC' => 0, 'ND' => 1, 'NC' => 2];
            usort($validas, fn($a, $b) => $orden[$a['clase']] <=> $orden[$b['clase']]);

            foreach ($validas as $f) {
                $idCliente = $clientes[$f['cuit_receptor']] ??= $this->clienteParaCuit($f);

                $idAsociado = $f['id_comprobante_asociado']
                    ?? ($f['fila_asociada'] ? $idPorFila[$f['fila_asociada']] : null);

                $comprobante = TesIngComprobanteEntity::create([
                    'id_razon' => $idRazon,
                    'id_cliente' => $idCliente,
                    'id_tipo_comprobante' => $f['id_tipo_comprobante'],
                    'punto_venta' => $f['punto_venta'],
                    'numero' => $f['numero'],
                    'fecha_emision' => $f['fecha_emision'],
                    'importe_neto_gravado' => $f['importe_neto_gravado'],
                    'importe_no_gravado' => $f['importe_no_gravado'],
                    'importe_exento' => $f['importe_exento'],
                    'importe_iva' => $f['importe_iva'],
                    'importe_otros_tributos' => $f['importe_otros_tributos'],
                    'importe_total' => $f['importe_total'],
                    // NC: aplicarNotaCredito() la deja con lo que no pudo aplicar (saldo a favor).
                    'saldo' => $f['importe_total'],
                    'cae' => $f['cae'],
                    'id_comprobante_asociado' => $idAsociado,
                    'id_importacion' => $importacion->id_importacion,
                    'cod_usuario' => $this->user->cod_usuario,
                    'fecha_registra' => $this->fechaActual,
                ]);
                $idPorFila[$f['fila']] = $comprobante->id_comprobante;

                $lineas = array_map(fn($i) => [
                    'id_comprobante' => str_starts_with($i['ref'], 'fila:') ? $idPorFila[(int) substr($i['ref'], 5)] : (int) $i['ref'],
                    'importe' => $i['importe'],
                ], $f['imputaciones'] ?? []);

                if ($f['clase'] === 'NC') {
                    $this->aplicarNotaCredito($comprobante, $lineas);
                } elseif ($f['clase'] === 'ND') {
                    // Informativo (R-00000762): no cambia el saldo de la ND ni el de las facturas.
                    foreach ($lineas as $l) {
                        TesIngNotaDebitoFacturaEntity::create(['id_comprobante_nd' => $comprobante->id_comprobante] + $l);
                    }
                }

                $asiento = $this->asientos->crearAsientoComprobanteVenta([
                    'id_comprobante' => $comprobante->id_comprobante,
                    'id_razon' => $idRazon,
                    'clase' => $f['clase'],
                    'descripcion' => $f['descripcion'],
                    'fecha_emision' => $f['fecha_emision'],
                    'cliente' => $f['denominacion_receptor'],
                    'cuit' => $f['cuit_receptor'],
                    'importe_ingreso' => $f['importe_neto_gravado'] + $f['importe_no_gravado'] + $f['importe_exento'],
                    'importe_iva' => $f['importe_iva'],
                    'importe_total' => $f['importe_total'],
                ], $f['id_periodo_contable']);

                $comprobante->id_asiento_contable = $asiento->id_asiento_contable;
                $comprobante->save();
            }

            return [
                'id_importacion' => $importacion->id_importacion,
                'importados' => count($validas),
                'observados' => count($analisis['filas']) - count($validas),
            ];
        });
    }

    /**
     * Aplica la NC a sus facturas con el importe resuelto para cada una (con la fila bloqueada); lo
     * que sobra queda en `saldo` de la NC como saldo a favor del cliente.
     *
     * Estas imputaciones llevan el mismo `fecha_registra` que la NC: es lo que las distingue de las
     * aplicaciones de saldo a favor posteriores (ver esImputacionDeLaImportacion()).
     *
     * @param array $lineas [['id_comprobante' => int, 'importe' => float], ...]
     */
    private function aplicarNotaCredito(TesIngComprobanteEntity $nc, array $lineas): void
    {
        $aplicado = 0;
        foreach ($lineas as $l) {
            $factura = TesIngComprobanteEntity::where('id_comprobante', $l['id_comprobante'])->lockForUpdate()->first();

            if (!$factura || $factura->id_razon != $nc->id_razon || $factura->id_cliente != $nc->id_cliente) {
                throw new Exception("La NC {$nc->punto_venta}-{$nc->numero} apunta a una factura de otro cliente o razón social.");
            }

            $importe = round((float) $l['importe'], 2);
            if ($importe <= 0) {
                continue;
            }
            // El saldo se validó en la vista previa; si cambió desde entonces, no se aplica de más.
            if ($importe > (float) $factura->saldo + 0.009) {
                throw new Exception("La factura {$factura->punto_venta}-{$factura->numero} tiene saldo {$factura->saldo} y la NC {$nc->punto_venta}-{$nc->numero} le asigna {$importe}. Volvé a revisar el archivo.");
            }

            TesIngImputacionEntity::create([
                'id_comprobante' => $factura->id_comprobante,
                'id_comprobante_nc' => $nc->id_comprobante,
                'importe' => $importe,
                'cod_usuario' => $this->user->cod_usuario,
                'fecha_registra' => $this->fechaActual,
            ]);
            $factura->saldo = round((float) $factura->saldo - $importe, 2);
            $factura->save();
            $aplicado += $importe;
        }

        $nc->saldo = round((float) $nc->importe_total - $aplicado, 2);
        $nc->save();
    }

    /**
     * La imputación de una NC hecha al importarla (a una o varias facturas) no se deshace desde la
     * cuenta corriente. Se graba con el mismo `fecha_registra` que la NC; una aplicación de saldo a
     * favor posterior se hace en otro momento.
     */
    private function esImputacionDeLaImportacion(TesIngImputacionEntity $i, TesIngComprobanteEntity $nc): bool
    {
        return (string) $i->fecha_registra === (string) $nc->fecha_registra;
    }

    /**
     * Usa el saldo a favor de una NC para cancelar otra FC/ND del mismo cliente y razón social.
     * No lleva asiento: es Deudores contra Deudores del mismo cliente (el crédito ya quedó en
     * Deudores con el asiento de la NC).
     */
    public function aplicarSaldoNotaCredito($idNc, $idFactura, $importe): TesIngImputacionEntity
    {
        $importe = round((float) $importe, 2);
        if ($importe <= 0) {
            throw new Exception('El importe a aplicar tiene que ser mayor a cero.');
        }

        return DB::transaction(function () use ($idNc, $idFactura, $importe) {
            $nc = $this->comprobanteBloqueado($idNc, ['NC'], 'Nota de crédito');
            $factura = $this->comprobanteBloqueado($idFactura, ['FC', 'ND'], 'Factura');

            // Razón social y cliente de las dos puntas: si falta alguno, no coincide y corta.
            if (!$nc->id_razon || !$nc->id_cliente || $nc->id_razon != $factura->id_razon || $nc->id_cliente != $factura->id_cliente) {
                throw new Exception('La nota de crédito y la factura tienen que ser de la misma razón social y del mismo cliente.');
            }
            if ($importe > (float) $nc->saldo + 0.009) {
                throw new Exception("La NC {$nc->punto_venta}-{$nc->numero} tiene {$nc->saldo} a favor y se quieren aplicar {$importe}.");
            }
            if ($importe > (float) $factura->saldo + 0.009) {
                throw new Exception("La factura {$factura->punto_venta}-{$factura->numero} tiene saldo {$factura->saldo} y se quieren aplicar {$importe}.");
            }

            $nc->saldo = round((float) $nc->saldo - $importe, 2);
            $nc->save();
            $factura->saldo = round((float) $factura->saldo - $importe, 2);
            $factura->save();

            return TesIngImputacionEntity::create([
                'id_comprobante' => $factura->id_comprobante,
                'id_comprobante_nc' => $nc->id_comprobante,
                'importe' => $importe,
                'cod_usuario' => $this->user->cod_usuario,
                'fecha_registra' => $this->fechaActual,
            ]);
        });
    }

    /**
     * Deshace una aplicación de saldo a favor hecha con aplicarSaldoNotaCredito(). La aplicación
     * original de la NC a sus facturas (la de la importación) no se deshace por acá.
     */
    public function desaplicarSaldoNotaCredito($idImputacion): void
    {
        DB::transaction(function () use ($idImputacion) {
            $i = TesIngImputacionEntity::lockForUpdate()->find($idImputacion);
            if (!$i || !$i->id_comprobante_nc || $i->anulado) {
                throw new Exception('Aplicación de nota de crédito inexistente o ya deshecha.');
            }
            $nc = $this->comprobanteBloqueado($i->id_comprobante_nc, ['NC'], 'Nota de crédito');
            if ($this->esImputacionDeLaImportacion($i, $nc)) {
                throw new Exception('Es la aplicación de la NC a su factura al importarla: no se deshace desde acá.');
            }
            $factura = TesIngComprobanteEntity::lockForUpdate()->find($i->id_comprobante);

            $nc->saldo = round((float) $nc->saldo + (float) $i->importe, 2);
            $nc->save();
            $factura->saldo = round((float) $factura->saldo + (float) $i->importe, 2);
            $factura->save();
            $this->anularImputacion($i);
        });
    }

    /**
     * R-00000737: corrige a qué factura está aplicada una NC (la imputación hecha al importarla o
     * una aplicación de saldo a favor posterior), desde Imputación a facturas de la orden de cobranza.
     *
     * Sin $idFacturaNueva la quita: la factura recupera el saldo y el importe vuelve a la NC como
     * saldo a favor. Con $idFacturaNueva la pasa a esa FC/ND (mismo cliente, razón y letra) hasta lo
     * que admita su saldo; lo que no entra queda como saldo a favor en la NC.
     *
     * La imputación original no se borra: queda anulada con quién y cuándo. Si era la de la
     * importación, la nueva hereda su `fecha_registra` para que la cuenta corriente la siga tratando
     * como tal (esImputacionDeLaImportacion()); quién la hizo queda en `cod_usuario`.
     * No lleva asiento: es Deudores contra Deudores del mismo cliente.
     *
     * @return array ['aplicado' => float, 'a_favor' => float]
     */
    public function corregirAplicacionNotaCredito($idImputacion, $idFacturaNueva = null): array
    {
        return DB::transaction(function () use ($idImputacion, $idFacturaNueva) {
            $i = TesIngImputacionEntity::lockForUpdate()->find($idImputacion);
            if (!$i || !$i->id_comprobante_nc || $i->anulado) {
                throw new Exception('Esa aplicación de la nota de crédito ya no existe o ya se corrigió. Actualizá la pantalla.');
            }
            $nc = $this->comprobanteBloqueado($i->id_comprobante_nc, ['NC'], 'Nota de crédito');
            $vieja = TesIngComprobanteEntity::lockForUpdate()->find($i->id_comprobante);
            $deLaImportacion = $this->esImputacionDeLaImportacion($i, $nc);
            $importe = round((float) $i->importe, 2);

            $nueva = null;
            if ($idFacturaNueva) {
                if ($idFacturaNueva == $i->id_comprobante) {
                    throw new Exception('La nota de crédito ya está aplicada a esa factura.');
                }
                $nueva = $this->comprobanteBloqueado($idFacturaNueva, ['FC', 'ND'], 'Factura');
                if ($nueva->id_razon != $nc->id_razon || $nueva->id_cliente != $nc->id_cliente) {
                    throw new Exception('La factura tiene que ser de la misma razón social y del mismo cliente que la nota de crédito.');
                }
                if ($this->letra($nueva) !== $this->letra($nc)) {
                    throw new Exception('La factura tiene que ser de la misma letra que la nota de crédito.');
                }
                if ((float) $nueva->saldo <= 0) {
                    throw new Exception("La factura {$nueva->punto_venta}-{$nueva->numero} no tiene saldo.");
                }
            }

            // 1) Deshace la aplicación actual.
            $this->anularImputacion($i);
            $vieja->saldo = round((float) $vieja->saldo + $importe, 2);
            $vieja->save();
            $nc->saldo = round((float) $nc->saldo + $importe, 2);

            // 2) La aplica a la factura nueva, hasta su saldo.
            $aplicado = 0;
            if ($nueva) {
                $aplicado = round(min($importe, (float) $nueva->saldo), 2);
                TesIngImputacionEntity::create([
                    'id_comprobante' => $nueva->id_comprobante,
                    'id_comprobante_nc' => $nc->id_comprobante,
                    'importe' => $aplicado,
                    'cod_usuario' => $this->user->cod_usuario,
                    'fecha_registra' => $deLaImportacion ? $nc->getRawOriginal('fecha_registra') : $this->fechaActual,
                ]);
                $nueva->saldo = round((float) $nueva->saldo - $aplicado, 2);
                $nueva->save();
                $nc->saldo = round((float) $nc->saldo - $aplicado, 2);
            }

            // 3) La factura asociada de la NC (la de la importación) sigue a la corrección.
            if ($deLaImportacion && $nc->id_comprobante_asociado == $vieja->id_comprobante) {
                $nc->id_comprobante_asociado = $nueva
                    ? $nueva->id_comprobante
                    : TesIngImputacionEntity::where('id_comprobante_nc', $nc->id_comprobante)
                        ->where('anulado', 0)
                        ->where('fecha_registra', $nc->getRawOriginal('fecha_registra'))
                        ->orderBy('id_imputacion')
                        ->value('id_comprobante');
            }
            $nc->save();

            return ['aplicado' => $aplicado, 'a_favor' => round($importe - $aplicado, 2)];
        });
    }

    /**
     * Corrige a qué factura corresponde una ND (R-00000770). Sin $idFacturaNueva quita la asociación;
     * con ella la pasa a esa factura (mismo cliente, razón y letra, con saldo) por el mismo monto.
     *
     * Es informativo (R-00000762): no cambia el saldo de la ND ni el de las facturas, ni lleva asiento.
     * Las ND importadas antes de R-00000762 no tienen filas en tb_tes_ing_nd_factura: su única factura
     * está en `id_comprobante_asociado`.
     */
    public function corregirFacturaNotaDebito($idNd, $idFactura, $idFacturaNueva = null): void
    {
        DB::transaction(function () use ($idNd, $idFactura, $idFacturaNueva) {
            $nd = $this->comprobanteBloqueado($idNd, ['ND'], 'Nota de débito');
            $filas = TesIngNotaDebitoFacturaEntity::where('id_comprobante_nd', $nd->id_comprobante)
                ->orderBy('id_nd_factura')->lockForUpdate()->get();
            $fila = $filas->firstWhere('id_comprobante', $idFactura);
            if (!$fila && !($filas->isEmpty() && $nd->id_comprobante_asociado == $idFactura)) {
                throw new Exception('La nota de débito ya no está asociada a esa factura. Actualizá la pantalla.');
            }

            if ($idFacturaNueva) {
                if ($idFacturaNueva == $idFactura || $filas->contains('id_comprobante', $idFacturaNueva)) {
                    throw new Exception('La nota de débito ya está asociada a esa factura.');
                }
                $nueva = $this->comprobanteBloqueado($idFacturaNueva, ['FC'], 'Factura');
                if ($nueva->id_razon != $nd->id_razon || $nueva->id_cliente != $nd->id_cliente) {
                    throw new Exception('La factura tiene que ser de la misma razón social y del mismo cliente que la nota de débito.');
                }
                if ($this->letra($nueva) !== $this->letra($nd)) {
                    throw new Exception('La factura tiene que ser de la misma letra que la nota de débito.');
                }
                if ((float) $nueva->saldo <= 0) {
                    throw new Exception("La factura {$nueva->punto_venta}-{$nueva->numero} no tiene saldo.");
                }
            }

            if ($fila && $idFacturaNueva) {
                $fila->id_comprobante = $idFacturaNueva;
                $fila->save();
            } elseif ($fila) {
                $fila->delete();
                $filas = $filas->where('id_nd_factura', '!=', $fila->id_nd_factura);
            }

            // La factura asociada de la ND es la primera de sus filas; sin filas, la nueva o ninguna.
            $nd->id_comprobante_asociado = $filas->isNotEmpty() ? $filas->first()->id_comprobante : $idFacturaNueva;
            $nd->save();
        });
    }

    private function anularImputacion(TesIngImputacionEntity $i): void
    {
        $i->anulado = 1;
        $i->cod_usuario_anula = $this->user->cod_usuario;
        $i->fecha_anula = $this->fechaActual;
        $i->save();
    }

    private function letra(TesIngComprobanteEntity $c): ?string
    {
        return DB::table('tb_tes_ing_tipo_comprobante')->where('id_tipo_comprobante', $c->id_tipo_comprobante)->value('letra');
    }

    private function comprobanteBloqueado($id, array $clases, string $nombre): TesIngComprobanteEntity
    {
        $c = TesIngComprobanteEntity::lockForUpdate()->find($id);
        $clase = $c ? DB::table('tb_tes_ing_tipo_comprobante')->where('id_tipo_comprobante', $c->id_tipo_comprobante)->value('clase') : null;
        if (!$c || $c->anulado || !in_array($clase, $clases)) {
            throw new Exception("{$nombre} inexistente o anulada.");
        }
        return $c;
    }

    private function clienteParaCuit(array $f): int
    {
        $cliente = TesIngClienteEntity::where('cuit', $f['cuit_receptor'])->first();
        if ($cliente) {
            return $cliente->id_cliente;
        }

        // Alta con la denominación de ARCA. Si el CUIT es de una empresa del grupo, queda marcado.
        $razonGrupo = RazonSocialModelo::where('cuit', $f['cuit_receptor'])->value('id_razon');

        return TesIngClienteEntity::create([
            'cuit' => $f['cuit_receptor'],
            'razon_social' => $f['denominacion_receptor'] ?? $f['cuit_receptor'],
            'id_razon_grupo' => $razonGrupo,
            'activo' => 1,
            'cod_usuario' => $this->user->cod_usuario,
            'fecha_registra' => $this->fechaActual,
        ])->id_cliente;
    }

    private function analizar(string $ruta, $idRazon, array $asociaciones): array
    {
        $razon = RazonSocialModelo::where('id_razon', $idRazon)->where('activo', 1)->first();
        if (!$razon || empty($razon->cuit)) {
            throw new Exception('Razón social inexistente, inactiva o sin CUIT.');
        }

        $leido = $this->lector->leer($ruta);
        $errores = [];

        // Que el archivo sea de la razón elegida: si no se puede verificar, corta (no se asume).
        if (empty($leido['cuit_emisor'])) {
            $errores[] = 'No se encontró el CUIT del emisor en el título del archivo: no se puede verificar que sea de ' . $razon->razon_social . '.';
        } elseif ($leido['cuit_emisor'] !== preg_replace('/\D/', '', $razon->cuit)) {
            $errores[] = "El archivo es del CUIT {$leido['cuit_emisor']}, no de {$razon->razon_social} ({$razon->cuit}).";
        }

        foreach ([RazonCuentaContableEntity::TIPO_VENTA_DEUDOR, RazonCuentaContableEntity::TIPO_VENTA_INGRESO] as $tipo) {
            if (!$this->tieneCuenta($idRazon, $tipo)) {
                $errores[] = "{$razon->razon_social} no tiene configurada la cuenta contable {$tipo}.";
            }
        }
        $tieneCuentaIva = $this->tieneCuenta($idRazon, RazonCuentaContableEntity::TIPO_VENTA_IVA);

        $tipos = DB::table('tb_tes_ing_tipo_comprobante')->where('vigente', 1)->get()->keyBy('id_tipo_comprobante');
        $clientes = TesIngClienteEntity::whereIn('cuit', array_column($leido['filas'], 'cuit_receptor'))->get()->keyBy('cuit');
        $periodos = [];
        $vistos = [];

        $filas = [];
        foreach ($leido['filas'] as $f) {
            $e = [];
            $tipo = $tipos[$f['id_tipo_comprobante']] ?? null;
            $f['clase'] = $tipo->clase ?? null;
            $f['letra'] = $tipo->letra ?? null;
            $f['descripcion'] = ($tipo->descripcion ?? $f['tipo_texto']) . ' ' . sprintf('%05d-%08d', $f['punto_venta'], $f['numero']);

            if (!$tipo) $e[] = "Tipo de comprobante \"{$f['tipo_texto']}\" no admitido (sólo FC, NC y ND A/B).";
            if (!$f['fecha_emision']) $e[] = 'Fecha inválida.';
            if (!$f['punto_venta'] || !$f['numero']) $e[] = 'Punto de venta o número inválido.';
            if ($f['numero_hasta'] && $f['numero_hasta'] != $f['numero']) $e[] = 'Rango de comprobantes (desde ≠ hasta): no admitido.';
            if ($f['moneda'] && !in_array(mb_strtoupper($f['moneda']), self::MONEDAS_PESOS)) $e[] = "Moneda {$f['moneda']}: sólo pesos.";
            if (!TesIngClienteRepository::cuitValido($f['cuit_receptor'])) $e[] = 'CUIT del receptor inválido.';

            $importes = ['importe_neto_gravado', 'importe_no_gravado', 'importe_exento', 'importe_otros_tributos', 'importe_iva', 'importe_total'];
            if (in_array(null, array_map(fn($k) => $f[$k], $importes), true)) {
                $e[] = 'Importe inválido.';
            } else {
                if ($f['importe_total'] <= 0) $e[] = 'Importe total debe ser mayor a cero.';
                if ($f['importe_otros_tributos'] > 0) $e[] = 'Tiene otros tributos: todavía no hay cuenta contable para imputarlos.';
                if ($f['importe_iva'] > 0 && !$tieneCuentaIva) $e[] = 'Tiene IVA y la razón social no tiene configurada la cuenta de IVA débito fiscal.';
                $suma = $f['importe_neto_gravado'] + $f['importe_no_gravado'] + $f['importe_exento'] + $f['importe_otros_tributos'] + $f['importe_iva'];
                if (abs($suma - $f['importe_total']) > 0.009) $e[] = 'La suma de neto, no gravado, exento, IVA y tributos no da el total.';
            }

            $clave = "{$f['id_tipo_comprobante']}-{$f['punto_venta']}-{$f['numero']}";
            if (isset($vistos[$clave])) $e[] = "Repetido en el archivo (fila {$vistos[$clave]}).";
            $vistos[$clave] ??= $f['fila'];

            if ($tipo && $f['punto_venta'] && $f['numero'] && TesIngComprobanteEntity::where([
                'id_razon' => $idRazon,
                'id_tipo_comprobante' => $f['id_tipo_comprobante'],
                'punto_venta' => $f['punto_venta'],
                'numero' => $f['numero'],
            ])->exists()) {
                $e[] = 'Ya importado.';
            }

            $f['id_periodo_contable'] = null;
            if ($f['fecha_emision']) {
                $yymm = substr($f['fecha_emision'], 2, 2) . substr($f['fecha_emision'], 5, 2);
                $periodos[$yymm] ??= $this->periodos->findByExistsPeriodoActivo($yymm, $idRazon)?->id_periodo_contable ?? false;
                $f['id_periodo_contable'] = $periodos[$yymm] ?: null;
                if (!$f['id_periodo_contable']) $e[] = "El período contable {$yymm} no está abierto para {$razon->razon_social}.";
            }

            $cliente = $clientes[$f['cuit_receptor']] ?? null;
            $f['id_cliente'] = $cliente->id_cliente ?? null;
            $f['cliente_nuevo'] = !$cliente;
            $f['avisos'] = $cliente ? [] : ['Cliente nuevo: se da de alta con la denominación de ARCA.'];
            $f['errores'] = $e;
            $filas[] = $f;
        }

        $filas = $this->resolverAsociaciones($filas, $idRazon, $asociaciones);

        foreach ($filas as &$f) {
            $f['estado'] = empty($f['errores']) ? 'OK' : 'OBSERVADA';
        }

        return [
            'razon' => ['id_razon' => $razon->id_razon, 'razon_social' => $razon->razon_social, 'cuit' => $razon->cuit],
            'cuit_emisor' => $leido['cuit_emisor'],
            'errores' => $errores,
            'filas' => $filas,
        ];
    }

    /**
     * NC (obligatoria) y ND (opcional): la factura asociada tiene que ser del mismo cliente, razón y
     * letra, con o sin saldo. La NC también puede aplicar a una ND (R-00000735); la ND, sólo a
     * facturas (una o varias, R-00000762). Si la NC supera el saldo (descontando otras NC del archivo a la misma), el excedente
     * queda como saldo a favor en la NC.
     */
    private function resolverAsociaciones(array $filas, $idRazon, array $asociaciones): array
    {
        $comprobantesDelArchivo = array_filter($filas, fn($f) => in_array($f['clase'], ['FC', 'ND']) && empty($f['errores']));
        $saldoUsado = [];

        foreach ($filas as &$f) {
            $f['candidatas'] = [];
            $f['id_comprobante_asociado'] = null;
            $f['fila_asociada'] = null;

            if (!in_array($f['clase'], ['NC', 'ND']) || !empty($f['errores'])) {
                continue;
            }

            $clases = $f['clase'] === 'NC' ? ['FC', 'ND'] : ['FC'];

            $enBase = TesIngComprobanteEntity::query()
                ->join('tb_tes_ing_tipo_comprobante as t', 't.id_tipo_comprobante', '=', 'tb_tes_ing_comprobante.id_tipo_comprobante')
                ->where('tb_tes_ing_comprobante.id_razon', $idRazon)
                ->where('tb_tes_ing_comprobante.id_cliente', $f['id_cliente'] ?? 0)
                ->whereIn('t.clase', $clases)
                ->where('t.letra', $f['letra'])
                ->where('tb_tes_ing_comprobante.anulado', 0)
                // también las ya cobradas: la NC puede aplicar a una factura sin saldo
                ->orderByDesc('tb_tes_ing_comprobante.saldo')
                ->orderBy('fecha_emision')
                ->get(['id_comprobante', 't.clase', 'punto_venta', 'numero', 'fecha_emision', 'importe_total', 'saldo']);

            foreach ($enBase as $c) {
                $f['candidatas'][] = [
                    'ref' => (string) $c->id_comprobante,
                    'descripcion' => sprintf('%s %s %05d-%08d', $c->clase, $f['letra'], $c->punto_venta, $c->numero),
                    'fecha_emision' => $c->fecha_emision,
                    'importe_total' => (float) $c->importe_total,
                    'saldo' => (float) $c->saldo,
                ];
            }
            foreach ($comprobantesDelArchivo as $fc) {
                if (in_array($fc['clase'], $clases) && $fc['cuit_receptor'] === $f['cuit_receptor'] && $fc['letra'] === $f['letra']) {
                    $f['candidatas'][] = [
                        'ref' => 'fila:' . $fc['fila'],
                        'descripcion' => $fc['descripcion'] . " (fila {$fc['fila']} de este archivo)",
                        'fecha_emision' => $fc['fecha_emision'],
                        'importe_total' => $fc['importe_total'],
                        'saldo' => $fc['importe_total'],
                    ];
                }
            }

            if ($f['clase'] === 'NC') {
                $this->resolverImputacionesNc($f, $asociaciones[$f['fila']] ?? null, $saldoUsado);
                continue;
            }

            $this->resolverFacturasNd($f, $asociaciones[$f['fila']] ?? null);
        }
        unset($f);

        // Una ND del archivo que quedó observada no se graba: la NC que le aplica tampoco puede.
        $observadas = array_column(array_filter($filas, fn($f) => $f['clase'] === 'ND' && !empty($f['errores'])), 'descripcion', 'fila');
        foreach ($filas as &$f) {
            if ($f['clase'] !== 'NC') {
                continue;
            }
            foreach ($f['imputaciones'] ?? [] as $i) {
                $fila = str_starts_with($i['ref'], 'fila:') ? (int) substr($i['ref'], 5) : null;
                if ($fila !== null && isset($observadas[$fila])) {
                    $f['errores'][] = "{$observadas[$fila]} (fila {$fila}) está observada: hay que corregirla para poder aplicarle esta NC.";
                }
            }
        }
        unset($f);

        return $filas;
    }

    /**
     * Facturas a las que corresponde una ND y cuánto va a cada una (R-00000762). Opcional, y puede
     * quedar una parte sin asignar. `$valor` es una ref (una factura: toda la ND) o [['ref', 'importe'], ...].
     *
     * A diferencia de la NC es informativo: la ND se cobra aparte con su propio saldo, así que no se
     * mira ni se descuenta el saldo de las facturas.
     */
    private function resolverFacturasNd(array &$f, $valor): void
    {
        $f['imputaciones'] = [];
        $plata = fn($n) => number_format($n, 2, ',', '.');

        $lineas = is_array($valor)
            ? array_values(array_filter($valor, fn($l) => is_array($l) && trim((string) ($l['ref'] ?? '')) !== ''))
            : (trim((string) $valor) !== '' ? [['ref' => (string) $valor, 'importe' => $f['importe_total']]] : []);

        $errores = [];
        $imputaciones = [];
        foreach ($lineas as $l) {
            $ref = (string) $l['ref'];
            $elegida = collect($f['candidatas'])->firstWhere('ref', $ref);
            if (!$elegida) {
                $errores[] = 'La factura elegida no es del mismo cliente, razón social y letra.';
                continue;
            }
            if (isset($imputaciones[$ref])) {
                $errores[] = "{$elegida['descripcion']} está elegida más de una vez.";
                continue;
            }
            $importe = is_numeric($l['importe'] ?? null) ? round((float) $l['importe'], 2) : 0;
            if ($importe <= 0) {
                $errores[] = "Indicar un monto mayor a cero para {$elegida['descripcion']}.";
                continue;
            }
            $imputaciones[$ref] = ['ref' => $ref, 'importe' => $importe];
        }

        $asignado = round(array_sum(array_column($imputaciones, 'importe')), 2);
        if (empty($errores) && $asignado > $f['importe_total'] + 0.009) {
            $errores[] = "Se asignan {$plata($asignado)} y la nota de débito es de {$plata($f['importe_total'])}.";
        }

        if ($errores) {
            array_push($f['errores'], ...$errores);
            return;
        }

        if ($imputaciones) {
            $f['imputaciones'] = array_values($imputaciones);
            $this->asociarFactura($f, $f['imputaciones'][0]['ref']);
        }
    }

    /**
     * Facturas a las que aplica una NC y cuánto va a cada una (R-00000712). `$valor` es una ref
     * (una factura: aplica todo lo que admita su saldo, como antes) o [['ref', 'importe'], ...] con
     * el monto que eligió el usuario para cada factura. El saldo de cada factura descuenta lo que le
     * asignan otras NC del mismo archivo. Lo que la NC no aplica queda como saldo a favor del
     * cliente en la propia NC (README 9, respuesta 6 de la segunda ronda).
     *
     * Deja en la fila `imputaciones` = [['ref', 'importe'], ...]; la primera factura queda como
     * factura asociada de la NC.
     */
    private function resolverImputacionesNc(array &$f, $valor, array &$saldoUsado): void
    {
        $f['imputaciones'] = [];
        $plata = fn($n) => number_format($n, 2, ',', '.');

        $lineas = is_array($valor)
            ? array_values(array_filter($valor, fn($l) => is_array($l) && trim((string) ($l['ref'] ?? '')) !== ''))
            : (trim((string) $valor) !== '' ? [['ref' => (string) $valor, 'importe' => null]] : []);

        if (empty($lineas)) {
            $f['errores'][] = empty($f['candidatas'])
                ? 'NC sin comprobante al que aplicar: el cliente no tiene facturas ni notas de débito de la misma letra.'
                : 'Elegir la factura o nota de débito a la que aplica la NC.';
            return;
        }

        $refs = array_map(fn($l) => (string) $l['ref'], $lineas);
        if (count($refs) !== count(array_unique($refs))) {
            $f['errores'][] = 'El mismo comprobante está elegido más de una vez.';
            return;
        }

        $errores = [];
        $imputaciones = [];
        $usado = $saldoUsado; // se confirma sólo si la NC queda sin errores
        foreach ($lineas as $l) {
            $ref = (string) $l['ref'];
            $elegida = collect($f['candidatas'])->firstWhere('ref', $ref);
            if (!$elegida) {
                $errores[] = 'El comprobante elegido no es del mismo cliente, razón social y letra.';
                continue;
            }

            $disponible = max(0, round($elegida['saldo'] - ($usado[$ref] ?? 0), 2));
            if (!array_key_exists('importe', $l) || $l['importe'] === null || $l['importe'] === '') {
                if (count($lineas) > 1) {
                    $errores[] = "Falta el importe a asignar a {$elegida['descripcion']}.";
                    continue;
                }
                $importe = min($f['importe_total'], $disponible);
            } elseif (!is_numeric($l['importe']) || $l['importe'] < 0) {
                $errores[] = "Importe inválido para {$elegida['descripcion']}.";
                continue;
            } else {
                $importe = round((float) $l['importe'], 2);
            }

            if ($importe > $disponible + 0.009) {
                $errores[] = "{$elegida['descripcion']} tiene saldo {$plata($disponible)}: no se le pueden asignar {$plata($importe)}.";
                continue;
            }

            $usado[$ref] = ($usado[$ref] ?? 0) + $importe;
            $imputaciones[] = ['ref' => $ref, 'importe' => $importe];
        }

        $asignado = round(array_sum(array_column($imputaciones, 'importe')), 2);
        if (empty($errores) && $asignado > $f['importe_total'] + 0.009) {
            $errores[] = "Se asignan {$plata($asignado)} y la nota de crédito es de {$plata($f['importe_total'])}.";
        }

        if ($errores) {
            array_push($f['errores'], ...$errores);
            return;
        }

        $saldoUsado = $usado;
        $f['imputaciones'] = $imputaciones;
        $this->asociarFactura($f, $imputaciones[0]['ref']);

        if ($f['importe_total'] > $asignado + 0.009) {
            $f['avisos'][] = count($imputaciones) === 1
                ? 'Aplica ' . $plata($asignado) . ' a ' . collect($f['candidatas'])->firstWhere('ref', $imputaciones[0]['ref'])['descripcion']
                    . '; quedan ' . $plata($f['importe_total'] - $asignado) . ' como saldo a favor del cliente.'
                : 'Quedan ' . $plata($f['importe_total'] - $asignado) . ' sin asignar como saldo a favor del cliente.';
        }
    }

    private function asociarFactura(array &$f, string $ref): void
    {
        if (str_starts_with($ref, 'fila:')) {
            $f['fila_asociada'] = (int) substr($ref, 5);
        } else {
            $f['id_comprobante_asociado'] = (int) $ref;
        }
    }

    private function tieneCuenta($idRazon, string $tipo): bool
    {
        return RazonCuentaContableEntity::where('id_razon', $idRazon)
            ->where('tipo_contraparte', $tipo)
            ->where('vigente', 1)
            ->whereNotNull('id_detalle_plan')
            ->exists();
    }
}
