<?php

namespace App\Http\Controllers\CostosPrestacionales\Repository;

use App\Exports\CostosPrestacionales\LibroXlsx;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Excel de costos prestacionales (R-00000755): las mismas hojas que en OSPF, por obra social.
 *
 * El detalle se lee y se escribe mes a mes para no tener todo el período en memoria.
 */
class MatrizCostosRepository
{
    /** AUTORIZADA y PARCIALMENTE AUTORIZADA (tb_tipo_estado_prestacion). */
    private const ESTADOS_VALIDOS = ConsumoRepository::AUTORIZACION_VIGENTE;
    private const FACTURA_ANULADA = 4;
    private const LOTE = 5000;
    private const MESES = ['ENE', 'FEB', 'MAR', 'ABR', 'MAY', 'JUN', 'JUL', 'AGO', 'SEP', 'OCT', 'NOV', 'DIC'];

    private $costos;

    private $filtros;
    private $padron;
    private $titulares;
    private $empresas;
    private $parentescos;
    private $practicas;
    /** [práctica|trámite => [tipo, regla]] */
    private $clasificadas = [];
    /** Hoja "Equivalencias" */
    private $equivalencias = [];

    public function __construct(CostosPrestacionalesRepository $costos)
    {
        $this->costos = $costos;
    }

    /** @return string ruta del .xlsx temporal */
    public function generar(object $filtros): string
    {
        $this->filtros = $filtros;
        $this->padron = $this->costos->getPadron($filtros);
        $this->titulares = DB::table('tb_padron')->where('id_parentesco', '00')->orderBy('activo')->orderBy('id')
            ->pluck(DB::raw("TRIM(CONCAT(apellidos, ' ', nombre)) as titular"), 'cuil_benef')->all();
        $this->empresas = $this->getEmpresas();
        $this->parentescos = DB::table('tb_parentesco')->pluck('parentesco', 'id_parentesco')->all();
        $this->practicas = $this->costos->getPracticas();

        $consumo = $this->costos->getConsumo($filtros, $this->padron);
        $ordenes = $this->costos->getOrdenes($filtros, $this->padron);
        $prestadores = $this->costos->porPrestador($consumo);

        $libro = new LibroXlsx();
        try {
            $subtitulo = $this->subtitulo();
            $hojas = [];
            foreach ($this->columnas() as $clave => [$nombre, $columnas]) {
                $hojas[$clave] = $libro->hoja($nombre, $subtitulo, $columnas, !in_array($clave, ['resumen', 'alcance'], true));
            }

            $this->escribirResumen($hojas['resumen'], $consumo, $ordenes);
            $this->escribirMensual($hojas['mensual'], $consumo['afiliados'], $ordenes);
            $this->escribirGruposYBeneficiarios($hojas['grupos'], $hojas['beneficiarios'], $consumo['afiliados'], $ordenes);
            $this->escribirPadron($hojas['padron']);
            $this->escribirTipos($hojas['tipos'], $this->escribirDetalle($hojas['detalle']));
            $this->escribirPrestadores($hojas['prestadores'], $prestadores, $this->escribirLiquidaciones($hojas['liquidaciones'], $prestadores));
            $this->escribirEquivalencias($hojas['equivalencias']);
            $this->escribirAlcance($hojas['alcance']);

            return $libro->guardar();
        } catch (\Throwable $th) {
            $libro->descartar();
            throw $th;
        }
    }

    // ------------------------------------------------------------------ hojas

    /** Hojas en el orden del libro: [clave => [nombre, columnas]] */
    private function columnas(): array
    {
        $origenes = [];
        foreach (CostosPrestacionalesRepository::ORIGENES as $id => $nombre) {
            $origenes[] = [$id, $nombre, 'monto'];
        }
        $autorizado = [CostosPrestacionalesRepository::AUTORIZADO, 'Autorizado (no suma al costo)', 'monto', 16];
        $meses = array_map(fn ($m) => ['m_' . $m, self::MESES[(int) substr($m, 5) - 1] . ' ' . substr($m, 0, 4), 'monto'], $this->filtros->meses);
        $tipos = [];
        foreach (ClasificadorPracticas::CATEGORIAS as $i => $tipo) {
            $tipos[] = ['tipo_' . $i, $tipo, 'cantidad', 16];
        }
        $obra = ['obra_social', 'Obra social', 'texto', 26];
        $grupo = [
            $obra, ['cuil_titular', 'CUIL titular'], ['titular', 'Titular', 'texto', 34],
            ['cuit_empresa', 'CUIT empresa'], ['empresa', 'Empresa', 'texto', 34],
        ];
        $beneficiario = array_merge($grupo, [
            ['cuil', 'CUIL beneficiario'], ['dni', 'DNI', 'texto', 12], ['nombre', 'Beneficiario', 'texto', 34], ['parentesco', 'Parentesco', 'texto', 30],
        ]);
        $practica = [['codigo', 'Código práctica', 'texto', 14], ['practica', 'Práctica', 'texto', 50], ['tipo', 'Tipo de prestación', 'texto', 32]];

        return [
            'resumen' => ['Resumen', array_merge([
                $obra, ['titulares', 'Titulares', 'cantidad'], ['beneficiarios', 'Beneficiarios', 'cantidad'],
                ['solicitadas', 'Autorizaciones solicitadas', 'cantidad', 15], ['autorizadas', 'Autorizadas', 'cantidad'],
                ['no_autorizadas', 'No autorizadas, vencidas, anuladas o pendientes', 'cantidad', 24], ['bonos', 'Bonos de consulta', 'cantidad'],
                ['ordenes', 'Órdenes (autorizadas + bonos)', 'cantidad', 16], ['ordenes_mes', 'Órdenes por mes', 'decimal'],
            ], $origenes, [
                ['costo', 'Costo total', 'monto'], ['participacion', '% del total', 'porcentaje'], ['promedio_mensual', 'Promedio mensual', 'monto'],
                ['por_beneficiario', 'Costo por beneficiario', 'monto'], ['por_beneficiario_mes', 'Costo por beneficiario y mes', 'monto'],
                $autorizado,
                ['con_consumo', 'Beneficiarios con consumo', 'cantidad', 16], ['prestadores', 'Prestadores con facturas liquidadas', 'cantidad', 18],
            ])],
            'mensual' => ['Evolución mensual', array_merge([
                $obra, ['mes', 'Mes', 'texto', 10], ['solicitadas', 'Autorizaciones solicitadas', 'cantidad', 15], ['autorizadas', 'Autorizadas', 'cantidad'],
                ['bonos', 'Bonos de consulta', 'cantidad'], ['con_consumo', 'Beneficiarios con consumo', 'cantidad', 16],
            ], $origenes, [['costo', 'Costo total', 'monto'], $autorizado])],
            'tipos' => ['Por tipo de prestación', [
                $obra, ['tipo', 'Tipo de prestación', 'texto', 38], ['cantidad', 'Cantidad', 'cantidad'], ['coseguro', 'Coseguro', 'monto'],
                ['promedio', 'Coseguro promedio', 'monto'], ['participacion', '% del coseguro de la obra social', 'porcentaje', 16],
            ]],
            'grupos' => ['Grupos familiares', array_merge($grupo, [
                ['integrantes', 'Integrantes activos', 'cantidad'], ['con_consumo', 'Integrantes con consumo', 'cantidad', 15],
                ['ordenes', 'Órdenes', 'cantidad'], ['costo', 'Costo total del grupo', 'monto'],
            ], $meses, [['promedio', 'Promedio mensual', 'monto'], ['por_integrante', 'Costo por integrante', 'monto'], $autorizado])],
            'beneficiarios' => ['Beneficiarios', array_merge($beneficiario, [
                ['ordenes', 'Órdenes', 'cantidad'], ['costo', 'Costo total', 'monto'],
            ], $meses, [['promedio', 'Promedio mensual', 'monto'], $autorizado])],
            'prestadores' => ['Prestadores', array_merge([
                ['ranking', 'Ranking', 'cantidad', 10], ['prestador', 'Prestador', 'texto', 44], ['domicilio', 'Domicilio', 'texto', 34], ['localidad', 'Localidad', 'texto', 26],
                ['facturas', 'Facturas', 'cantidad'], ['liquidaciones', 'Liquidaciones', 'cantidad'], ['beneficiarios', 'Beneficiarios atendidos', 'cantidad'],
                ['costo', 'Costo liquidado', 'monto'], ['participacion', '% del total', 'porcentaje'], ['acumulado', '% acumulado', 'porcentaje'],
                ['meses', 'Meses con actividad', 'cantidad'],
            ], $tipos)],
            'detalle' => ['Detalle órdenes', array_merge(
                [['fuente', 'Fuente', 'texto', 13], ['fecha', 'Fecha', 'fecha'], ['numero', 'Nro. de trámite', 'texto', 18], ['estado', 'Estado', 'texto', 26]],
                $beneficiario,
                $practica,
                [['cant_solicitada', 'Cant. solicitada', 'cantidad'], ['cant_autorizada', 'Cant. autorizada', 'cantidad'], ['coseguro', 'Coseguro', 'monto']]
            )],
            'liquidaciones' => ['Liquidaciones', array_merge(
                [['fecha_liquidacion', 'Fecha liquidación', 'fecha'], ['fecha', 'Fecha prestación', 'fecha'], ['liquidacion', 'Liquidación', 'texto', 12], ['factura', 'Factura', 'texto', 20], ['periodo', 'Período factura', 'texto', 12], ['prestador', 'Prestador', 'texto', 44]],
                $beneficiario,
                $practica,
                [['cantidad', 'Cantidad', 'cantidad'], ['facturado', 'Facturado', 'monto'], ['aprobado', 'Aprobado', 'monto'], ['debitado', 'Debitado', 'monto']]
            )],
            'padron' => ['Padrón', array_merge($beneficiario, [['nacimiento', 'Fecha nacimiento', 'fecha'], ['alta', 'Fecha alta', 'fecha']])],
            'equivalencias' => ['Equivalencias', [
                ['fuente', 'Fuente', 'texto', 14], ['codigo', 'Código', 'texto', 12], ['practica', 'Práctica', 'texto', 60], ['seccion', 'Sección del nomenclador', 'texto', 34],
                ['tipo', 'Tipo de prestación', 'texto', 38], ['regla', 'Regla aplicada', 'texto', 50], ['usos', 'Usos en el período', 'cantidad'],
            ]],
            'alcance' => ['Alcance', [['tema', 'Tema', 'texto', 34], ['detalle', 'Detalle', 'parrafo']]],
        ];
    }

    private function escribirResumen($hoja, array $consumo, array $ordenes): void
    {
        $meses = count($this->filtros->meses);
        $resumen = $this->costos->porObraSocial($this->padron, $consumo, $ordenes, $meses);

        $prestadorPorFactura = $this->costos->getPrestadorPorFactura(array_keys($consumo['facturas']));
        $prestadores = [];
        foreach ($consumo['facturas'] as $idFactura => $f) {
            foreach ($f['afiliados'] as $dni => $_) {
                $prestadores[$this->padron[$dni]['obra_social']][$prestadorPorFactura[$idFactura] ?? 0] = true;
            }
        }
        $prestadores['TOTAL'] = array_flip(array_map(fn ($id) => $prestadorPorFactura[$id] ?? 0, array_keys($consumo['facturas'])));

        $fila = fn (array $f) => $f + [
            'no_autorizadas' => max(0, $f['solicitadas'] - $f['autorizadas']),
            'ordenes_mes' => $f['ordenes'] / $meses,
            'prestadores' => count($prestadores[$f['obra_social']] ?? []),
        ];
        foreach ($resumen['filas'] as $f) {
            $hoja->fila($fila($f));
        }
        $hoja->fila($fila($resumen['total']), true);
    }

    private function escribirMensual($hoja, array $consumo, array $ordenes): void
    {
        $filas = [];
        $sumar = function (string $obra, string $mes, string $campo, $valor) use (&$filas) {
            $filas["$obra|$mes"][$campo] = ($filas["$obra|$mes"][$campo] ?? 0) + $valor;
        };
        foreach ($consumo as $dni => $porMes) {
            foreach ($porMes as $mes => $origenes) {
                $obra = $this->padron[$dni]['obra_social'];
                $sumar($obra, $mes, 'con_consumo', 1);
                foreach ($origenes as $origen => $monto) {
                    $sumar($obra, $mes, $origen, $monto);
                }
                $sumar($obra, $mes, 'costo', CostosPrestacionalesRepository::costo($origenes));
            }
        }
        foreach ($ordenes as $dni => $porMes) {
            foreach ($porMes as $mes => $cantidades) {
                foreach ($cantidades as $campo => $cantidad) {
                    $sumar($this->padron[$dni]['obra_social'], $mes, $campo, $cantidad);
                }
            }
        }
        ksort($filas);
        foreach ($filas as $clave => $f) {
            [$obra, $mes] = explode('|', $clave);
            $hoja->fila(['obra_social' => $obra, 'mes' => $mes] + $f);
        }
    }

    /** @param array $tipos [obra social => [tipo => [cantidad, coseguro]]] */
    private function escribirTipos($hoja, array $tipos): void
    {
        $total = [];
        ksort($tipos);
        foreach ($tipos as $obra => $porTipo) {
            foreach ($porTipo as $tipo => [$cantidad, $coseguro]) {
                $total[$tipo] = [($total[$tipo][0] ?? 0) + $cantidad, ($total[$tipo][1] ?? 0) + $coseguro];
            }
        }
        foreach ($tipos + ['TOTAL' => $total] as $obra => $porTipo) {
            $suma = array_sum(array_column($porTipo, 1));
            uasort($porTipo, fn ($a, $b) => $b[1] <=> $a[1]);
            foreach ($porTipo as $tipo => [$cantidad, $coseguro]) {
                $hoja->fila([
                    'obra_social' => $obra,
                    'tipo' => $tipo,
                    'cantidad' => $cantidad,
                    'coseguro' => $coseguro,
                    'promedio' => $coseguro / $cantidad,
                    'participacion' => $suma > 0 ? $coseguro / $suma * 100 : 0,
                ], $obra === 'TOTAL');
            }
        }
    }

    private function escribirGruposYBeneficiarios($hojaGrupos, $hojaBeneficiarios, array $consumo, array $ordenes): void
    {
        $meses = count($this->filtros->meses);
        $autorizado = CostosPrestacionalesRepository::AUTORIZADO;
        $grupos = [];
        $beneficiarios = [];
        foreach ($this->padron as $dni => $a) {
            if (!$a['vigente'] && !isset($consumo[$dni]) && !isset($ordenes[$dni])) {
                continue;
            }
            $porMes = array_filter(array_map([CostosPrestacionalesRepository::class, 'costo'], $consumo[$dni] ?? []));
            $autorizadoAfiliado = array_sum(array_column($consumo[$dni] ?? [], $autorizado));
            $cantidad = 0;
            foreach ($ordenes[$dni] ?? [] as $o) {
                $cantidad += $o['autorizadas'] + $o['bonos'];
            }
            $beneficiarios[$dni] = [$cantidad, $porMes, $autorizadoAfiliado];

            $g = $grupos[$a['cuil_titular']] ?? ['dni' => $dni, 'integrantes' => 0, 'con_consumo' => 0, 'ordenes' => 0, 'meses' => [], 'autorizado' => 0];
            // La obra social del grupo es la del titular, si está entre las elegidas
            if ($a['parentesco'] === '00') {
                $g['dni'] = $dni;
            }
            $g['integrantes'] += $a['vigente'] ? 1 : 0;
            $g['con_consumo'] += $porMes ? 1 : 0;
            $g['ordenes'] += $cantidad;
            $g['autorizado'] += $autorizadoAfiliado;
            foreach ($porMes as $mes => $monto) {
                $g['meses'][$mes] = ($g['meses'][$mes] ?? 0) + $monto;
            }
            $grupos[$a['cuil_titular']] = $g;
        }

        $columnasMes = function (array $porMes) {
            $columnas = [];
            foreach ($porMes as $mes => $monto) {
                $columnas['m_' . $mes] = $monto;
            }

            return $columnas;
        };

        uasort($grupos, fn ($a, $b) => array_sum($b['meses']) <=> array_sum($a['meses']));
        foreach ($grupos as $g) {
            $costo = array_sum($g['meses']);
            $hojaGrupos->fila($this->datosAfiliado($g['dni']) + $columnasMes($g['meses']) + [
                'integrantes' => $g['integrantes'],
                'con_consumo' => $g['con_consumo'],
                'ordenes' => $g['ordenes'],
                'costo' => $costo,
                'promedio' => $costo / $meses,
                'por_integrante' => $g['integrantes'] ? $costo / $g['integrantes'] : null,
                $autorizado => $g['autorizado'],
            ]);
        }
        unset($grupos);

        uasort($beneficiarios, fn ($a, $b) => array_sum($b[1]) <=> array_sum($a[1]));
        foreach ($beneficiarios as $dni => [$cantidad, $porMes, $autorizadoAfiliado]) {
            $costo = array_sum($porMes);
            $hojaBeneficiarios->fila($this->datosAfiliado($dni) + $columnasMes($porMes) + [
                'ordenes' => $cantidad,
                'costo' => $costo,
                'promedio' => $costo / $meses,
                $autorizado => $autorizadoAfiliado,
            ]);
        }
    }

    /** @param array $tipos [cod_prestador => [tipo => cantidad]] */
    private function escribirPrestadores($hoja, array $prestadores, array $tipos): void
    {
        foreach ($prestadores as $p) {
            foreach (ClasificadorPracticas::CATEGORIAS as $i => $tipo) {
                $p['tipo_' . $i] = $tipos[$p['id_prestador']][$tipo] ?? 0;
            }
            $hoja->fila($p);
        }
    }

    /**
     * Cada práctica de las autorizaciones y cada bono. El coseguro de la cabecera se reparte entre
     * sus prácticas, igual que en la pantalla, para que el total cierre.
     *
     * @return array [obra social => [tipo => [cantidad, coseguro]]]
     */
    private function escribirDetalle($hoja): array
    {
        $estados = DB::table('tb_tipo_estado_prestacion')->pluck('descripcion', 'cod_tipo_estado')->all();
        $tiposBono = DB::table('tb_tipo_bono')->pluck('descripcion', 'cod_tipo_bono')->all();
        $tipos = [];
        $sumar = function (string $obra, string $tipo, float $coseguro) use (&$tipos) {
            $tipos[$obra][$tipo] = [($tipos[$obra][$tipo][0] ?? 0) + 1, ($tipos[$obra][$tipo][1] ?? 0) + $coseguro];
        };

        foreach ($this->filtros->meses as $mes) {
            $rango = $this->rangoMes($mes);
            $filas = DB::table('tb_prestaciones_medicas as p')
                ->join('tb_prestaciones_medicas_detalle as d', 'd.cod_prestacion', '=', 'p.cod_prestacion')
                ->leftJoin('tb_prestacion_medicas_detalle_tramite as tr', 'tr.id_detalle_tramite', '=', 'p.id_detalle_tramite')
                ->whereBetween('p.fecha_registra', $rango)
                ->orderBy('p.fecha_registra')
                ->get([
                    'p.cod_prestacion', 'p.numero_tramite', 'p.fecha_registra', 'p.cod_tipo_estado', 'p.deleted_at', 'p.dni_afiliado',
                    'p.monto_pagar as total', 'tr.id_tipo_tramite as tramite', 'd.id_identificador_practica as id_practica',
                    'd.cantidad_solicitada', 'd.cantidad_autorizada', 'd.monto_pagar', 'd.estado_autoriza',
                ]);

            $porTramite = [];
            foreach ($filas as $f) {
                $f->valida = $f->deleted_at === null && in_array((int) $f->cod_tipo_estado, self::ESTADOS_VALIDOS, true) && $f->estado_autoriza !== 'NO';
                if ($f->valida) {
                    $t = $porTramite[$f->cod_prestacion] ?? [0, 0];
                    $porTramite[$f->cod_prestacion] = [$t[0] + (float) $f->monto_pagar, $t[1] + 1];
                }
            }
            foreach ($filas as $f) {
                $dni = ConsumoRepository::dni($f->dni_afiliado);
                if (!isset($this->padron[$dni])) {
                    continue;
                }
                $coseguro = 0.0;
                [$tipo, $practica] = $this->clasificar('Autorización', $f->id_practica, $f->tramite);
                if ($f->valida) {
                    [$suma, $lineas] = $porTramite[$f->cod_prestacion];
                    $coseguro = (float) $f->total * ($suma > 0 ? (float) $f->monto_pagar / $suma : 1 / $lineas);
                    $sumar($this->padron[$dni]['obra_social'], $tipo, $coseguro);
                }
                $hoja->fila($this->datosAfiliado($dni) + [
                    'fuente' => 'Autorización',
                    'fecha' => $f->fecha_registra,
                    'numero' => $f->numero_tramite,
                    'estado' => $f->deleted_at !== null ? 'ANULADA' : ($f->valida || $f->estado_autoriza !== 'NO' ? ($estados[$f->cod_tipo_estado] ?? null) : 'PRÁCTICA NO AUTORIZADA'),
                    'codigo' => $practica->codigo ?? null,
                    'practica' => $practica->nombre ?? null,
                    'tipo' => $tipo,
                    'cant_solicitada' => (int) $f->cantidad_solicitada,
                    'cant_autorizada' => $f->valida ? (int) $f->cantidad_autorizada : 0,
                    'coseguro' => $coseguro,
                ]);
            }
            unset($filas, $porTramite);

            // Los bonos no tienen número de trámite: va el número de bono
            $bonos = $this->costos->bonosValidos()
                ->whereBetween('fecha_registra', $rango)
                ->orderBy('fecha_registra')
                ->get(['dni_afiliado', 'cod_bono', 'fecha_registra', 'costo_bono', 'especialidad', 'cod_tipo_bono']);
            foreach ($bonos as $b) {
                $dni = ConsumoRepository::dni($b->dni_afiliado);
                if (!isset($this->padron[$dni])) {
                    continue;
                }
                $sumar($this->padron[$dni]['obra_social'], ClasificadorPracticas::CONSULTAS, (float) $b->costo_bono);
                $hoja->fila($this->datosAfiliado($dni) + [
                    'fuente' => 'Bono',
                    'fecha' => $b->fecha_registra,
                    'numero' => $b->cod_bono,
                    'estado' => 'VIGENTE',
                    'practica' => trim(($tiposBono[$b->cod_tipo_bono] ?? 'Bono') . ' - ' . trim((string) $b->especialidad), ' -'),
                    'tipo' => ClasificadorPracticas::CONSULTAS,
                    'cant_solicitada' => 1,
                    'cant_autorizada' => 1,
                    'coseguro' => (float) $b->costo_bono,
                ]);
            }
        }

        return $tipos;
    }

    /**
     * Cada práctica liquidada.
     *
     * @return array [cod_prestador => [tipo => cantidad de prácticas]]
     */
    private function escribirLiquidaciones($hoja, array $prestadores): array
    {
        $nombres = array_column($prestadores, 'prestador', 'id_prestador');
        $tipos = [];
        foreach ($this->filtros->meses as $mes) {
            $liquidaciones = DB::table('tb_liquidaciones as l')
                ->join('tb_facturacion_datos as f', 'f.id_factura', '=', 'l.id_factura')
                ->where('f.estado', '<>', self::FACTURA_ANULADA)
                ->whereBetween('l.fecha_registra', $this->rangoMes($mes))
                ->orderBy('l.fecha_registra')
                ->get([
                    'l.id_liquidacion', 'l.fecha_registra', 'l.dni_afiliado', 'l.total_facturado', 'l.total_aprobado', 'l.total_debitado',
                    'f.id_prestador', 'f.tipo_letra', 'f.sucursal', 'f.numero', 'f.periodo',
                ]);

            foreach ($liquidaciones->chunk(self::LOTE) as $lote) {
                $practicas = DB::table('tb_liquidaciones_detalle')
                    ->whereIn('id_liquidacion', $lote->pluck('id_liquidacion')->all())
                    ->get(['id_liquidacion', 'fecha_prestacion', 'id_identificador_practica as id_practica', 'cantidad', 'monto_facturado', 'monto_aprobado', 'monto_debitado'])
                    ->groupBy('id_liquidacion');

                foreach ($lote as $l) {
                    $dni = ConsumoRepository::dni($l->dni_afiliado);
                    if (!isset($this->padron[$dni])) {
                        continue;
                    }
                    $datos = $this->datosAfiliado($dni) + [
                        'fecha_liquidacion' => $l->fecha_registra,
                        'liquidacion' => $l->id_liquidacion,
                        'factura' => trim("{$l->tipo_letra} {$l->sucursal}-{$l->numero}"),
                        'periodo' => $l->periodo,
                        'prestador' => $nombres[$l->id_prestador] ?? CostosPrestacionalesRepository::SIN_PRESTADOR,
                    ];
                    // Sin prácticas cargadas va el total de la liquidación, que es lo que se suma al costo
                    if (!isset($practicas[$l->id_liquidacion])) {
                        $hoja->fila($datos + ['facturado' => $l->total_facturado, 'aprobado' => $l->total_aprobado, 'debitado' => $l->total_debitado]);
                        continue;
                    }
                    foreach ($practicas[$l->id_liquidacion] as $d) {
                        [$tipo, $practica] = $this->clasificar('Liquidación', $d->id_practica, null);
                        $tipos[$l->id_prestador][$tipo] = ($tipos[$l->id_prestador][$tipo] ?? 0) + 1;
                        $hoja->fila($datos + [
                            'fecha' => $d->fecha_prestacion,
                            'codigo' => $practica->codigo ?? null,
                            'practica' => $practica->nombre ?? null,
                            'tipo' => $tipo,
                            'cantidad' => $d->cantidad,
                            'facturado' => $d->monto_facturado,
                            'aprobado' => $d->monto_aprobado,
                            'debitado' => $d->monto_debitado,
                        ]);
                    }
                }
            }
            unset($liquidaciones);
        }

        return $tipos;
    }

    private function escribirPadron($hoja): void
    {
        foreach ($this->padron as $dni => $a) {
            if ($a['vigente']) {
                $hoja->fila($this->datosAfiliado($dni) + ['nacimiento' => $a['nacimiento'], 'alta' => $a['alta']]);
            }
        }
    }

    private function escribirEquivalencias($hoja): void
    {
        uasort($this->equivalencias, fn ($a, $b) => [$a['tipo'], $b['usos']] <=> [$b['tipo'], $a['usos']]);
        foreach ($this->equivalencias as $e) {
            $hoja->fila($e);
        }
    }

    private function escribirAlcance($hoja): void
    {
        $hoja->fila(['tema' => 'CÓMO SE ARMÓ'], true);
        foreach ([
            ['Obra social', 'Es la del afiliado en el padrón.'],
            ['Costo', 'Es lo liquidado (importe aprobado de cada práctica, ya sin los débitos), más discapacidad, reintegros reconocidos, prótesis y medicación de alto costo.'],
            ['Autorizado', 'Es el coseguro de las autorizaciones autorizadas o parcialmente autorizadas. Va en su propia columna y no suma al costo.'],
            ['Mes', 'Lo liquidado va en el mes en que se cargó la liquidación, aunque la atención sea anterior. Lo autorizado, en el mes de la autorización.'],
            ['Órdenes', 'Autorizaciones autorizadas o parcialmente autorizadas más bonos de consulta vigentes.'],
            ['Tipo de prestación', 'Los tipos no existen en el sistema: se deducen del nomenclador y del nombre de la práctica. La hoja "Equivalencias" muestra qué regla se usó en cada una.'],
            ['Empresa', 'Es la última que aportó por el titular en los 12 meses anteriores al cierre, según las transferencias de ARCA.'],
            ['Detalle de órdenes', 'No lleva prestador ni profesional porque las autorizaciones casi nunca los tienen identificados.'],
            ['Liquidaciones', 'Una fila por práctica liquidada. Si la liquidación no tiene prácticas cargadas va una sola fila con su total.'],
        ] as [$tema, $detalle]) {
            $hoja->fila(['tema' => $tema, 'detalle' => $detalle]);
        }
        $hoja->fila(['tema' => 'LIMITACIONES'], true);
        foreach ($this->costos->getLimitaciones() as $l) {
            $hoja->fila($l);
        }
    }

    // ------------------------------------------------------------------ datos

    private function datosAfiliado($dni): array
    {
        $a = $this->padron[$dni];
        [$cuit, $empresa] = $this->empresas[$a['cuil_titular']] ?? [null, null];

        return [
            'obra_social' => $a['obra_social'],
            'cuil_titular' => $a['cuil_titular'],
            'titular' => $this->titulares[$a['cuil_titular']] ?? null,
            'cuit_empresa' => $cuit,
            'empresa' => $empresa,
            'cuil' => $a['cuil'],
            'dni' => $a['dni'],
            'nombre' => $a['nombre'],
            'parentesco' => $this->parentescos[$a['parentesco']] ?? null,
        ];
    }

    /** Tipo y práctica, y de paso la cuenta para la hoja "Equivalencias". */
    private function clasificar(string $fuente, $idPractica, $tramite): array
    {
        $p = $this->practicas[$idPractica] ?? null;
        $clave = $idPractica . '|' . $tramite;
        $this->clasificadas[$clave] = $this->clasificadas[$clave] ?? $this->costos->clasificar($p, $tramite);
        [$tipo, $regla] = $this->clasificadas[$clave];

        $fila = "$fuente|$idPractica|$tipo|$regla";
        $this->equivalencias[$fila] = $this->equivalencias[$fila] ?? [
            'fuente' => $fuente,
            'codigo' => $p->codigo ?? null,
            'practica' => $p->nombre ?? null,
            'seccion' => $p->seccion ?? null,
            'tipo' => $tipo,
            'regla' => $regla,
            'usos' => 0,
        ];
        $this->equivalencias[$fila]['usos']++;

        return [$tipo, $p];
    }

    /** Última empresa que aportó por cada titular en los 12 meses anteriores al cierre: [cuil => [cuit, nombre]]. */
    private function getEmpresas(): array
    {
        $desde = Carbon::parse($this->filtros->hasta)->subMonthsNoOverflow(12)->format('Y-m-d');
        $nombres = DB::table('tb_empresa')->pluck('razon_social', 'cuit');
        $titulares = array_flip(array_column($this->padron, 'cuil_titular'));

        $empresas = [];
        $filas = DB::table('tb_transferencias')
            ->where('inddbcr', 'C')
            ->whereBetween('fecproc', [$desde, $this->filtros->hasta])
            ->groupBy('cuitapo', 'cuitcont')
            ->orderBy('ultima')
            ->get(['cuitapo', 'cuitcont', DB::raw('MAX(fecproc) as ultima')]);
        foreach ($filas as $f) {
            if (isset($titulares[$f->cuitapo])) {
                $empresas[$f->cuitapo] = [$f->cuitcont, trim((string) ($nombres[$f->cuitcont] ?? '')) ?: null];
            }
        }

        return $empresas;
    }

    private function rangoMes(string $mes): array
    {
        return ["{$mes}-01 00:00:00", Carbon::parse("{$mes}-01")->endOfMonth()->format('Y-m-d H:i:s')];
    }

    private function subtitulo(): string
    {
        $nombres = array_column($this->costos->getObrasSociales(), 'nombre', 'id');

        return implode(' · ', [
            $this->filtros->obras_sociales ? implode(', ', array_map(fn ($id) => $nombres[$id] ?? $id, $this->filtros->obras_sociales)) : 'Todas las obras sociales',
            'Período ' . $this->filtros->meses[0] . ' a ' . end($this->filtros->meses),
            'Generado ' . Carbon::now('America/Argentina/Buenos_Aires')->format('d/m/Y H:i'),
        ]);
    }
}
