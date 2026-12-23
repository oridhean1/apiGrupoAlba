<?php

namespace App\Http\Controllers\IndicadoresLiquidaciones\Repository;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * R-00000766: Indicadores de liquidaciones (tablero, delegaciones, débitos y tiempos), copiado de OSPF
 * (R-00000742). Diferencias con OSPF:
 * - El débito es solo el de la liquidación (tb_facturacion_datos.total_debitado_liquidacion): Alba no
 *   tiene débito directo en la factura. Es lo mismo que descuenta Tesorería (FacturasOpaRepository::pagableFactura).
 * - Pago confirmado: tb_tes_pago en estado pagado o pago parcial, igual que el superdashboard
 *   (FinanzasRepository). tb_tes_pago no tiene baja lógica.
 * - El detalle de la liquidación no tiene baja lógica.
 *
 * La unidad es la factura del prestador: el costo real se carga por factura, no por práctica.
 * Todos los informes y el detalle salen del mismo recorrido (facturas()) y de la misma condición
 * (cumple()), para que el detalle de un indicador tenga siempre lo que muestra el indicador.
 *
 * - Período: fecha de la primera liquidación de la factura. La fecha de liquidación de la factura
 *   se pisa al reliquidar.
 * - Facturado: neto de la factura (incluye IVA). Debitado: débito de la liquidación más el débito
 *   directo, con tope en lo facturado. Las que superan lo facturado se marcan como inconsistentes.
 * - Liquidado: facturado menos debitado; es lo que Tesorería aplica en la orden de pago.
 * - Pagado: lo aplicado en órdenes de pago con el pago confirmado, a la fecha de la consulta.
 * - Débitos por motivo: los renglones de la liquidación. Si suman más que el débito de la factura se
 *   reparten en proporción; lo que falta va a "Sin motivo en el detalle".
 */
class IndicadoresLiquidacionesRepository
{
    /** tb_facturacion_datos.estado: anulada */
    private const FACTURA_ANULADA = 4;
    /** tb_tes_pago.id_estado_orden_pago (tb_tes_estado_orden_pago): pagado, pago parcial */
    private const PAGO_CONFIRMADO = [5, 6];
    private const SIN_FILIAL = 'SIN FILIAL';
    private const SIN_MOTIVO = 0;
    private const ZONA_HORARIA = 'America/Argentina/Buenos_Aires';

    /** Antes de julio de 2025 casi no hay liquidaciones cargadas (Alba y OSV): no hay con qué comparar. */
    private const INICIO_DATOS = '2025-07-01';

    /** Tolerancia de redondeo, en pesos. */
    private const CENTAVOS = 1.0;

    /** Días máximos de cada tramo. */
    private const TRAMOS = ['0 a 7' => 7, '8 a 15' => 15, '16 a 30' => 30, '31 a 60' => 60, 'Más de 60' => PHP_INT_MAX];

    public const ESTADOS_PAGO = ['pagada', 'parcial', 'impaga', 'debitada_total'];
    public const INDICADORES = ['facturas', 'debitadas', 'pagadas', 'parciales', 'impagas', 'inconsistentes'];
    public const TIEMPOS = ['liquidacion', 'pago', 'impaga'];

    private $hoy;

    public function __construct()
    {
        $this->hoy = Carbon::now(self::ZONA_HORARIA)->format('Y-m-d');
    }

    /** Tablero, delegaciones, débitos y tiempos del período, en un solo recorrido. */
    public function getInforme(object $filtros): array
    {
        $total = $this->acumulador();
        $delegaciones = [];
        $prestadores = [];
        $motivos = [];
        $evolucion = [];
        $porMes = $this->dias($filtros->desde, $filtros->hasta) > 62;
        $tiempos = array_fill_keys(self::TIEMPOS, []);

        foreach ($this->facturas($filtros) as $f) {
            $this->sumar($total, $f);

            $delegaciones[$f->filial] = $delegaciones[$f->filial] ?? $this->acumulador();
            $this->sumar($delegaciones[$f->filial], $f);

            $prestadores[$f->id_prestador] = $prestadores[$f->id_prestador] ?? $this->acumulador() + ['prestador' => $f->prestador];
            $this->sumar($prestadores[$f->id_prestador], $f);

            foreach ($f->motivos as $id => $importe) {
                $motivos[$id] = $motivos[$id] ?? ['facturas' => 0, 'importe' => 0.0];
                $motivos[$id]['facturas']++;
                $motivos[$id]['importe'] += $importe;
            }

            $punto = $porMes ? substr($f->fecha_liquidacion, 0, 7) . '-01' : $f->fecha_liquidacion;
            $evolucion[$punto] = $evolucion[$punto] ?? ['fecha' => $punto, 'facturado' => 0.0, 'debitado' => 0.0, 'liquidado' => 0.0, 'pagado' => 0.0];
            foreach (['facturado', 'debitado', 'liquidado', 'pagado'] as $campo) {
                $evolucion[$punto][$campo] += $f->$campo;
            }

            foreach (self::TIEMPOS as $tiempo) {
                if ($f->dias[$tiempo] !== null) {
                    $tiempos[$tiempo][] = $f->dias[$tiempo];
                }
            }
        }
        ksort($evolucion);

        $tablero = $this->cerrar($total) + ['variacion' => null];
        $comparacion = $this->periodoAnterior($filtros->desde, $filtros->hasta);
        if ($comparacion) {
            $anterior = $this->acumulador();
            foreach ($this->facturas((object) array_merge((array) $filtros, $comparacion)) as $f) {
                $this->sumar($anterior, $f);
            }
            foreach (['facturado', 'debitado', 'liquidado', 'pagado', 'facturas'] as $campo) {
                $tablero['variacion'][$campo] = $this->variacion($total[$campo], $anterior[$campo]);
            }
        }

        return [
            'tablero' => $tablero,
            'comparacion' => $comparacion,
            'evolucion' => [
                'granularidad' => $porMes ? 'mes' : 'dia',
                'puntos' => array_map(fn ($p) => array_map(fn ($v) => is_float($v) ? round($v, 2) : $v, $p), array_values($evolucion)),
            ],
            'delegaciones' => $this->cerrarGrupos($delegaciones, 'filial'),
            'debitos' => [
                'motivos' => $this->cerrarMotivos($motivos, $total['debitado']),
                'prestadores' => array_values(array_filter(
                    $this->cerrarGrupos($prestadores, 'id_prestador'),
                    fn ($p) => $p['debitado'] > 0
                )),
            ],
            'tiempos' => array_map(fn ($tiempo) => $this->cerrarTiempo($tiempos[$tiempo]) + ['tiempo' => $tiempo], self::TIEMPOS),
        ];
    }

    /**
     * Facturas que componen un indicador, de la última liquidada a la primera.
     *
     * @param array $corte filial, prestador, motivo y/o tiempo + tramo de la fila sobre la que se hizo clic
     */
    public function getFacturas(object $filtros, string $indicador, array $corte, int $pagina, int $porPagina): array
    {
        $coinciden = [];
        $suma = $this->acumulador();
        foreach ($this->facturas($filtros) as $f) {
            if ($this->cumple($f, $indicador) && $this->cumpleCorte($f, $corte)) {
                $coinciden[] = $f;
                $this->sumar($suma, $f, $this->parteCorte($f, $corte));
            }
        }
        usort($coinciden, fn ($a, $b) => [$b->fecha_liquidacion, $b->id_factura] <=> [$a->fecha_liquidacion, $a->id_factura]);

        $filas = array_map(fn ($f) => [
            'id_factura' => $f->id_factura,
            'prestador' => $f->prestador,
            'cuit' => $f->cuit,
            'comprobante' => trim($f->tipo_letra . ' ' . $f->sucursal . '-' . $f->numero),
            'periodo' => $f->periodo,
            'filial' => $f->filial,
            'fecha_carga' => $f->fecha_carga,
            'fecha_liquidacion' => $f->fecha_liquidacion,
            'fecha_pago' => $f->fecha_pago,
            'facturado' => round($f->facturado, 2),
            'debitado' => round($f->debitado, 2),
            'debito_cargado' => round($f->debito_cargado, 2),
            'liquidado' => round($f->liquidado, 2),
            'pagado' => round($f->pagado, 2),
            'estado_pago' => $f->estado_pago,
            'inconsistente' => $f->inconsistente,
            // Con un motivo elegido, cuánto del débito corresponde a ese motivo
            'importe_motivo' => isset($corte['motivo']) ? round($f->motivos[$corte['motivo']] ?? 0, 2) : null,
            // Si la factura se reparte entre varios grupos, lo facturado que le toca al elegido
            'importe_grupo' => $this->parteCorte($f, $corte) < 1 ? round($f->facturado * $this->parteCorte($f, $corte), 2) : null,
        ], array_slice($coinciden, ($pagina - 1) * $porPagina, $porPagina));

        return [
            'total' => count($coinciden),
            'pagina' => $pagina,
            'por_pagina' => $porPagina,
            'resumen' => $this->cerrar($suma),
            'filas' => $filas,
        ];
    }

    /** Qué parte de la factura le toca al corte elegido: menos de 1 si se reparte entre varios grupos. */
    protected function parteCorte(object $f, array $corte): float
    {
        return 1.0;
    }

    public function getCatalogos(): array
    {
        $liquidadas = DB::table('tb_liquidaciones')->distinct()->select('id_factura');

        return [
            'filiales' => DB::table('tb_sindicatos')
                ->whereIn('cod_sindicato', DB::table('tb_facturacion_datos')->whereIn('id_factura', $liquidadas)->distinct()->select('cod_sindicato'))
                ->orderBy('nombre_sindicato')
                ->get(['cod_sindicato as id', 'nombre_sindicato as nombre']),
            'prestadores' => DB::table('tb_prestador')
                ->whereIn('cod_prestador', DB::table('tb_facturacion_datos')->whereIn('id_factura', $liquidadas)->distinct()->select('id_prestador'))
                ->orderBy('razon_social')
                ->get(['cod_prestador as id', 'razon_social as nombre', 'cuit']),
            'motivos' => DB::table('tb_liquidaciones_tipo_motivos_debito')
                ->orderBy('descripcion_motivo')
                ->get(['id_tipo_motivo_debito as id', 'descripcion_motivo as nombre']),
        ];
    }

    /** Facturas liquidadas en el período, con sus débitos por motivo y sus pagos. */
    protected function facturas(object $filtros): \Generator
    {
        $primeras = DB::table('tb_liquidaciones')
            ->groupBy('id_factura')
            ->havingRaw('MIN(fecha_registra) BETWEEN ? AND ?', [$filtros->desde . ' 00:00:00', $filtros->hasta . ' 23:59:59'])
            ->select('id_factura')
            ->selectRaw('DATE(MIN(fecha_registra)) as fecha_liquidacion');

        $facturas = DB::table('tb_facturacion_datos as f')
            ->joinSub($primeras, 'x', 'x.id_factura', '=', 'f.id_factura')
            ->leftJoin('tb_prestador as p', 'p.cod_prestador', '=', 'f.id_prestador')
            ->leftJoin('tb_sindicatos as s', 's.cod_sindicato', '=', 'f.cod_sindicato')
            ->where('f.estado', '<>', self::FACTURA_ANULADA)
            ->when($filtros->filiales, fn ($q) => $q->whereIn('f.cod_sindicato', $filtros->filiales))
            ->when($filtros->prestadores, fn ($q) => $q->whereIn('f.id_prestador', $filtros->prestadores))
            ->get([
                'f.id_factura', 'f.id_prestador', 'f.cod_sindicato', 'f.tipo_letra', 'f.sucursal', 'f.numero', 'f.periodo',
                'f.fecha_registra as fecha_carga', 'x.fecha_liquidacion', 'p.razon_social as prestador', 'p.cuit',
                's.nombre_sindicato as filial',
                DB::raw('IFNULL(f.total_neto, 0) as facturado'),
                DB::raw('IFNULL(f.total_debitado_liquidacion, 0) as debito_cargado'),
            ]);
        if ($facturas->isEmpty()) {
            return;
        }

        $ids = $facturas->pluck('id_factura')->all();
        $motivos = $this->motivosPorFactura($ids, $filtros->desde);
        $pagos = $this->pagosPorFactura($ids);

        foreach ($facturas as $f) {
            $f->facturado = (float) $f->facturado;
            $f->debito_cargado = (float) $f->debito_cargado;
            $f->debitado = min(max($f->debito_cargado, 0.0), $f->facturado);
            $f->inconsistente = $f->debito_cargado > $f->facturado + self::CENTAVOS;
            $f->liquidado = $f->facturado - $f->debitado;
            $f->pagado = (float) ($pagos[$f->id_factura]->pagado ?? 0);
            $f->fecha_pago = $pagos[$f->id_factura]->fecha_pago ?? null;
            $f->estado_pago = $this->estadoPago($f);
            $f->filial = trim((string) $f->filial) ?: self::SIN_FILIAL;
            $f->prestador = trim((string) $f->prestador) ?: 'PRESTADOR ' . $f->id_prestador;
            $f->motivos = $this->repartirMotivos($motivos[$f->id_factura] ?? [], $f->debitado);
            $f->dias = [
                'liquidacion' => $f->fecha_carga ? max(0, $this->dias($f->fecha_carga, $f->fecha_liquidacion)) : null,
                'pago' => $f->estado_pago === 'pagada' && $f->fecha_pago ? max(0, $this->dias($f->fecha_liquidacion, $f->fecha_pago)) : null,
                'impaga' => in_array($f->estado_pago, ['impaga', 'parcial'], true) ? max(0, $this->dias($f->fecha_liquidacion, $this->hoy)) : null,
            ];

            if ($filtros->estados_pago && !in_array($f->estado_pago, $filtros->estados_pago, true)) {
                continue;
            }
            yield $f;
        }
    }

    /**
     * Débito de cada renglón por motivo. Se recorre el detalle desde las liquidaciones del período:
     * la tabla no tiene índice por id_liquidacion y filtrar por factura la recorre entera igual.
     *
     * @return array [id_factura => [id_motivo => importe]]
     */
    private function motivosPorFactura(array $ids, string $desde): array
    {
        $buscadas = array_flip($ids);
        $motivos = [];
        DB::table('tb_liquidaciones_detalle as d')
            ->join('tb_liquidaciones as l', 'l.id_liquidacion', '=', 'd.id_liquidacion')
            ->where('d.monto_debitado', '>', 0)
            // Toda liquidación de una factura es posterior a la primera
            ->where('l.fecha_registra', '>=', $desde . ' 00:00:00')
            ->get(['l.id_factura', 'd.id_tipo_motivo_debito', 'd.monto_debitado'])
            ->each(function ($r) use (&$motivos, $buscadas) {
                if (!isset($buscadas[$r->id_factura])) {
                    return;
                }
                $motivo = (int) $r->id_tipo_motivo_debito ?: self::SIN_MOTIVO;
                $motivos[$r->id_factura][$motivo] = ($motivos[$r->id_factura][$motivo] ?? 0) + (float) $r->monto_debitado;
            });

        return $motivos;
    }

    /** @return array [id_factura => {pagado, fecha_pago}] */
    private function pagosPorFactura(array $ids): array
    {
        // Una fila por orden: con varios pagos parciales, el join directo sumaría lo aplicado una vez por pago.
        // Si falta la fecha de confirmación se usa la de registro.
        $confirmadas = DB::table('tb_tes_pago')
            ->whereIn('id_estado_orden_pago', self::PAGO_CONFIRMADO)
            ->groupBy('id_orden_pago')
            ->select('id_orden_pago')
            ->selectRaw('MAX(COALESCE(fecha_confirma_pago, fecha_registra)) as fecha_pago');

        $pagos = [];
        foreach (array_chunk($ids, 2000) as $lote) {
            DB::table('tb_tes_opa_factura as of')
                ->joinSub($confirmadas, 'p', 'p.id_orden_pago', '=', 'of.id_orden_pago')
                ->whereIn('of.id_factura', $lote)
                ->groupBy('of.id_factura')
                ->get([
                    'of.id_factura',
                    DB::raw('SUM(of.monto_aplicado) as pagado'),
                    DB::raw('DATE(MAX(p.fecha_pago)) as fecha_pago'),
                ])
                ->each(function ($p) use (&$pagos) {
                    $pagos[$p->id_factura] = $p;
                });
        }

        return $pagos;
    }

    /** Lleva los motivos de los renglones al débito de la factura. */
    private function repartirMotivos(array $motivos, float $debitado): array
    {
        if ($debitado <= 0) {
            return [];
        }
        $cargado = array_sum($motivos);
        if ($cargado > $debitado) {
            return array_map(fn ($importe) => $importe * $debitado / $cargado, $motivos);
        }
        if ($debitado - $cargado > self::CENTAVOS) {
            $motivos[self::SIN_MOTIVO] = ($motivos[self::SIN_MOTIVO] ?? 0) + $debitado - $cargado;
        }

        return $motivos;
    }

    private function estadoPago(object $f): string
    {
        if ($f->liquidado <= self::CENTAVOS) {
            return 'debitada_total';
        }
        if ($f->pagado >= $f->liquidado - self::CENTAVOS) {
            return 'pagada';
        }

        return $f->pagado > 0 ? 'parcial' : 'impaga';
    }

    private function cumple(object $f, string $indicador): bool
    {
        switch ($indicador) {
            case 'debitadas':
                return $f->debitado > 0;
            case 'pagadas':
                return $f->estado_pago === 'pagada';
            case 'parciales':
                return $f->estado_pago === 'parcial';
            case 'impagas':
                return $f->estado_pago === 'impaga';
            case 'inconsistentes':
                return $f->inconsistente;
            default:
                return true;
        }
    }

    protected function cumpleCorte(object $f, array $corte): bool
    {
        if (isset($corte['filial']) && $f->filial !== $corte['filial']) {
            return false;
        }
        if (isset($corte['prestador']) && (int) $f->id_prestador !== $corte['prestador']) {
            return false;
        }
        if (isset($corte['motivo']) && !isset($f->motivos[$corte['motivo']])) {
            return false;
        }
        if (isset($corte['tiempo'])) {
            $dias = $f->dias[$corte['tiempo']];
            if ($dias === null || (isset($corte['tramo']) && $this->tramo($dias) !== $corte['tramo'])) {
                return false;
            }
        }

        return true;
    }

    protected function acumulador(): array
    {
        return [
            'facturas' => 0, 'prestadores' => [], 'facturado' => 0.0, 'debitado' => 0.0, 'liquidado' => 0.0,
            'pagado' => 0.0, 'debitadas' => 0, 'pagadas' => 0, 'parciales' => 0, 'impagas' => 0, 'debitadas_total' => 0,
            'inconsistentes' => 0, 'dias_liquidacion' => [],
        ];
    }

    /** @param float $parte qué parte de los importes de la factura le toca al acumulador (1 = toda) */
    protected function sumar(array &$a, object $f, float $parte = 1.0): void
    {
        $a['facturas']++;
        $a['prestadores'][$f->id_prestador] = true;
        $a['facturado'] += $f->facturado * $parte;
        $a['debitado'] += $f->debitado * $parte;
        $a['liquidado'] += $f->liquidado * $parte;
        $a['pagado'] += $f->pagado * $parte;
        $a['debitadas'] += $f->debitado > 0 ? 1 : 0;
        $a['pagadas'] += $f->estado_pago === 'pagada' ? 1 : 0;
        $a['parciales'] += $f->estado_pago === 'parcial' ? 1 : 0;
        $a['impagas'] += $f->estado_pago === 'impaga' ? 1 : 0;
        $a['debitadas_total'] += $f->estado_pago === 'debitada_total' ? 1 : 0;
        $a['inconsistentes'] += $f->inconsistente ? 1 : 0;
        if ($f->dias['liquidacion'] !== null) {
            $a['dias_liquidacion'][] = $f->dias['liquidacion'];
        }
    }

    protected function cerrar(array $a): array
    {
        $dias = $a['dias_liquidacion'];

        return [
            'facturas' => $a['facturas'],
            'prestadores' => count($a['prestadores']),
            'facturado' => round($a['facturado'], 2),
            'debitado' => round($a['debitado'], 2),
            'liquidado' => round($a['liquidado'], 2),
            'pagado' => round($a['pagado'], 2),
            'pendiente_pago' => round(max(0, $a['liquidado'] - $a['pagado']), 2),
            'porcentaje_debitado' => $this->porcentaje($a['debitado'], $a['facturado']),
            'porcentaje_pagado' => $this->porcentaje($a['pagado'], $a['liquidado']),
            'debitadas' => $a['debitadas'],
            'pagadas' => $a['pagadas'],
            'parciales' => $a['parciales'],
            'impagas' => $a['impagas'],
            'debitadas_total' => $a['debitadas_total'],
            'inconsistentes' => $a['inconsistentes'],
            'dias_liquidacion_promedio' => $dias ? round(array_sum($dias) / count($dias), 1) : null,
        ];
    }

    /** Grupos cerrados, del de mayor facturado al de menor, con su participación en el total. */
    private function cerrarGrupos(array $grupos, string $clave): array
    {
        $facturado = array_sum(array_column($grupos, 'facturado'));
        $filas = [];
        foreach ($grupos as $id => $g) {
            $filas[] = [$clave => $id] + (isset($g['prestador']) ? ['prestador' => $g['prestador']] : [])
                + $this->cerrar($g)
                + ['participacion' => $this->porcentaje($g['facturado'], $facturado)];
        }
        usort($filas, fn ($a, $b) => $b['facturado'] <=> $a['facturado']);

        return $filas;
    }

    private function cerrarMotivos(array $motivos, float $debitado): array
    {
        $nombres = DB::table('tb_liquidaciones_tipo_motivos_debito')
            ->whereIn('id_tipo_motivo_debito', array_keys($motivos))
            ->pluck('descripcion_motivo', 'id_tipo_motivo_debito');

        $filas = [];
        foreach ($motivos as $id => $m) {
            $filas[] = [
                'id_motivo' => $id,
                'motivo' => $id === self::SIN_MOTIVO ? 'SIN MOTIVO EN EL DETALLE' : trim((string) ($nombres[$id] ?? 'MOTIVO ' . $id)),
                'facturas' => $m['facturas'],
                'importe' => round($m['importe'], 2),
                'participacion' => $this->porcentaje($m['importe'], $debitado),
            ];
        }
        usort($filas, fn ($a, $b) => $b['importe'] <=> $a['importe']);

        return $filas;
    }

    private function cerrarTiempo(array $dias): array
    {
        $tramos = array_fill_keys(array_keys(self::TRAMOS), 0);
        foreach ($dias as $d) {
            $tramos[$this->tramo($d)]++;
        }

        return [
            'facturas' => count($dias),
            'promedio' => $dias ? round(array_sum($dias) / count($dias), 1) : null,
            'mediana' => $this->mediana($dias),
            'tramos' => array_map(fn ($tramo, $facturas) => ['tramo' => (string) $tramo, 'facturas' => $facturas], array_keys($tramos), $tramos),
        ];
    }

    private function tramo(int $dias): string
    {
        foreach (self::TRAMOS as $tramo => $maximo) {
            if ($dias <= $maximo) {
                return (string) $tramo;
            }
        }

        return (string) array_key_last(self::TRAMOS);
    }

    /** Igual cantidad de meses completos (o de días) inmediatamente anteriores. */
    protected function periodoAnterior(string $desde, string $hasta): ?array
    {
        $inicio = Carbon::parse($desde);
        $fin = Carbon::parse($hasta);
        if ($inicio->day === 1 && $fin->isLastOfMonth()) {
            $meses = ($fin->year - $inicio->year) * 12 + $fin->month - $inicio->month + 1;
            $anterior = $inicio->copy()->subMonths($meses);
        } else {
            $anterior = $inicio->copy()->subDays($inicio->diffInDays($fin) + 1);
        }

        return $anterior->format('Y-m-d') < self::INICIO_DATOS
            ? null
            : ['desde' => $anterior->format('Y-m-d'), 'hasta' => $inicio->copy()->subDay()->format('Y-m-d')];
    }

    private function dias(string $desde, string $hasta): int
    {
        return (int) Carbon::parse(substr($desde, 0, 10))->diffInDays(Carbon::parse(substr($hasta, 0, 10)), false);
    }

    protected function variacion(float $actual, float $anterior): ?float
    {
        return $anterior > 0 ? round(($actual - $anterior) * 100 / $anterior, 1) : null;
    }

    protected function porcentaje(float $parte, float $total): ?float
    {
        return $total > 0 ? round($parte * 100 / $total, 1) : null;
    }

    private function mediana(array $valores): ?float
    {
        if (!$valores) {
            return null;
        }
        sort($valores);
        $medio = intdiv(count($valores), 2);

        return round(count($valores) % 2 ? $valores[$medio] : ($valores[$medio - 1] + $valores[$medio]) / 2, 1);
    }
}
