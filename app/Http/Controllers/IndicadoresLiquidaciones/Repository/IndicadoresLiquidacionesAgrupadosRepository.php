<?php

namespace App\Http\Controllers\IndicadoresLiquidaciones\Repository;

use Illuminate\Support\Facades\DB;

/**
 * R-00000766: informe económico (por prestador o rubro) y demanda de prácticas, sobre las mismas facturas
 * y filtros del tablero. Copiado de OSPF (R-00000742) sin la agrupación por tipo de gasto: Alba y OSV no
 * cargan el tipo de gasto en la liquidación.
 *
 * - Rubro: la familia de los artículos del detalle de la factura. El detalle suma el neto y casi siempre
 *   tiene una sola familia; si tiene más, la factura se reparte según el importe de cada una. Lo repartido
 *   se informa como estimado.
 * - Prácticas: cantidades de los renglones de la liquidación. El costo es el facturado del renglón, que solo
 *   se carga en una parte: se informa cuánto representa de lo facturado.
 */
class IndicadoresLiquidacionesAgrupadosRepository extends IndicadoresLiquidacionesRepository
{
    public const AGRUPACIONES = ['prestador', 'rubro'];

    private const SIN_GRUPO = [
        'rubro' => 'SIN RUBRO',
    ];
    private const SIN_PRACTICA = 0;

    /** Partes de cada factura en la agrupación del corte del detalle: [id_factura => [clave => parte]]. */
    private $partesCorte = [];

    /** Importes por grupo, con la variación de lo facturado contra el período anterior. */
    public function getEconomico(object $filtros, string $agrupacion): array
    {
        $actual = $this->agrupar($filtros, $agrupacion);
        $comparacion = $this->periodoAnterior($filtros->desde, $filtros->hasta);
        $anterior = $comparacion ? $this->agrupar((object) array_merge((array) $filtros, $comparacion), $agrupacion) : null;

        $filas = [];
        foreach ($actual['grupos'] as $clave => $g) {
            $previo = $anterior['grupos'][$clave]['facturado'] ?? 0.0;
            $filas[] = ['clave' => (string) $clave, 'nombre' => $actual['nombres'][$clave]]
                + $this->cerrar($g)
                + [
                    'participacion' => $this->porcentaje($g['facturado'], $actual['total']['facturado']),
                    'variacion' => $anterior ? $this->variacion($g['facturado'], $previo) : null,
                ];
        }
        usort($filas, fn ($a, $b) => $b['facturado'] <=> $a['facturado']);

        $total = $this->cerrar($actual['total']);
        $total['variacion'] = $anterior ? $this->variacion($actual['total']['facturado'], $anterior['total']['facturado']) : null;

        return [
            'agrupacion' => $agrupacion,
            'comparacion' => $comparacion,
            'total' => $total,
            'estimado' => [
                'facturado' => round($actual['estimado'], 2),
                'porcentaje' => $this->porcentaje($actual['estimado'], $actual['total']['facturado']),
            ],
            'filas' => $filas,
        ];
    }

    /** Prácticas liquidadas por cantidad, con el costo donde está cargado. */
    public function getDemanda(object $filtros): array
    {
        $facturado = 0.0;
        $ids = [];
        foreach ($this->facturas($filtros) as $f) {
            $ids[$f->id_factura] = true;
            $facturado += $f->facturado;
        }

        $practicas = [];
        $total = $this->acumuladorPractica();
        if ($ids) {
            $renglones = DB::table('tb_liquidaciones_detalle as d')
                ->join('tb_liquidaciones as l', 'l.id_liquidacion', '=', 'd.id_liquidacion')
                // Toda liquidación de una factura es posterior a la primera
                ->where('l.fecha_registra', '>=', $filtros->desde . ' 00:00:00')
                ->select(['l.id_factura', 'l.dni_afiliado', 'd.id_identificador_practica', 'd.cantidad', 'd.monto_facturado'])
                ->cursor();
            foreach ($renglones as $r) {
                if (!isset($ids[$r->id_factura])) {
                    continue;
                }
                $id = (int) $r->id_identificador_practica ?: self::SIN_PRACTICA;
                $practicas[$id] = $practicas[$id] ?? $this->acumuladorPractica();
                $this->sumarPractica($practicas[$id], $r);
                $this->sumarPractica($total, $r);
            }
        }

        $nombres = DB::table('tb_practicas_matriz')
            ->whereIn('id_identificador_practica', array_keys($practicas))
            ->get(['id_identificador_practica', 'codigo_practica', 'nombre_practica'])
            ->keyBy('id_identificador_practica');

        $filas = [];
        foreach ($practicas as $id => $p) {
            $practica = $nombres[$id] ?? null;
            $filas[] = [
                'id_practica' => $id,
                'codigo' => $practica ? trim((string) $practica->codigo_practica) : '',
                'nombre' => $practica ? preg_replace('/\s+/', ' ', trim((string) $practica->nombre_practica)) : 'SIN PRÁCTICA',
            ] + $this->cerrarPractica($p, $total['unidades']);
        }
        usort($filas, fn ($a, $b) => [$b['unidades'], $b['costo']] <=> [$a['unidades'], $a['costo']]);

        return [
            'total' => $this->cerrarPractica($total, $total['unidades']) + [
                'practicas' => count(array_diff_key($practicas, [self::SIN_PRACTICA => true])),
                'facturado' => round($facturado, 2),
                'porcentaje_costo' => $this->porcentaje($total['costo'], $facturado),
            ],
            'filas' => $filas,
        ];
    }

    public function getFacturas(object $filtros, string $indicador, array $corte, int $pagina, int $porPagina): array
    {
        if (isset($corte['agrupacion'])) {
            $facturas = iterator_to_array($this->facturas($filtros), false);
            $this->partesCorte = $this->partes($facturas, $corte['agrupacion'])['partes'];
        }

        return parent::getFacturas($filtros, $indicador, $corte, $pagina, $porPagina);
    }

    protected function cumpleCorte(object $f, array $corte): bool
    {
        if (isset($corte['agrupacion']) && !isset($this->partesCorte[$f->id_factura][$corte['clave']])) {
            return false;
        }

        return parent::cumpleCorte($f, $corte);
    }

    protected function parteCorte(object $f, array $corte): float
    {
        return isset($corte['agrupacion']) ? (float) ($this->partesCorte[$f->id_factura][$corte['clave']] ?? 0.0) : 1.0;
    }

    /** Totales del período y de cada grupo; estimado: lo facturado que se repartió entre grupos. */
    private function agrupar(object $filtros, string $agrupacion): array
    {
        $facturas = iterator_to_array($this->facturas($filtros), false);
        ['partes' => $partes, 'nombres' => $nombres] = $this->partes($facturas, $agrupacion);

        $total = $this->acumulador();
        $grupos = [];
        $estimado = 0.0;
        foreach ($facturas as $f) {
            $this->sumar($total, $f);
            $suyas = $partes[$f->id_factura];
            if (count($suyas) > 1) {
                $estimado += $f->facturado;
            }
            foreach ($suyas as $clave => $parte) {
                $grupos[$clave] = $grupos[$clave] ?? $this->acumulador();
                $this->sumar($grupos[$clave], $f, $parte);
            }
        }

        return ['total' => $total, 'grupos' => $grupos, 'nombres' => $nombres, 'estimado' => $estimado];
    }

    /**
     * Grupos de cada factura y qué parte le toca a cada uno.
     *
     * @return array ['partes' => [id_factura => [clave => parte]], 'nombres' => [clave => nombre]]
     */
    private function partes(array $facturas, string $agrupacion): array
    {
        if ($agrupacion === 'prestador') {
            $partes = [];
            $nombres = [];
            foreach ($facturas as $f) {
                $partes[$f->id_factura] = [$f->id_prestador => 1.0];
                $nombres[$f->id_prestador] = $f->prestador;
            }

            return ['partes' => $partes, 'nombres' => $nombres];
        }

        $ids = array_map(fn ($f) => $f->id_factura, $facturas);
        $pesos = $this->pesosRubro($ids);
        $partes = [];
        foreach ($ids as $id) {
            // Sin detalle: todo al grupo "sin"
            $suyos = $pesos['pesos'][$id] ?? [0 => 1.0];
            $suma = array_sum($suyos);
            $partes[$id] = $suma > 0
                ? array_map(fn ($peso) => $peso / $suma, $suyos)
                : array_fill_keys(array_keys($suyos), 1 / count($suyos));
        }
        $nombres = $pesos['nombres'] + [0 => self::SIN_GRUPO[$agrupacion]];

        return ['partes' => $partes, 'nombres' => $nombres];
    }

    /** Importe de cada familia de artículos en el detalle de la factura. */
    private function pesosRubro(array $ids): array
    {
        $pesos = [];
        $nombres = [];
        foreach (array_chunk($ids, 2000) as $lote) {
            DB::table('tb_facturacion_detalle as d')
                ->leftJoin('tb_articulos_matriz as a', 'a.id_articulo', '=', 'd.id_articulo')
                ->leftJoin('tb_articulos_familia as fa', 'fa.id_familia', '=', 'a.id_familia')
                ->whereIn('d.id_factura', $lote)
                ->groupBy('d.id_factura', 'fa.id_familia', 'fa.descripcion')
                ->get([
                    'd.id_factura', DB::raw('IFNULL(fa.id_familia, 0) as familia'), 'fa.descripcion',
                    DB::raw('SUM(IFNULL(d.total_importe, 0)) as importe'),
                ])
                ->each(function ($r) use (&$pesos, &$nombres) {
                    $pesos[$r->id_factura][$r->familia] = max(0.0, (float) $r->importe);
                    if ($r->familia) {
                        $nombres[$r->familia] = trim((string) $r->descripcion);
                    }
                });
        }

        return ['pesos' => $pesos, 'nombres' => $nombres];
    }

    private function acumuladorPractica(): array
    {
        return ['renglones' => 0, 'unidades' => 0, 'afiliados' => [], 'renglones_costo' => 0, 'unidades_costo' => 0, 'costo' => 0.0];
    }

    private function sumarPractica(array &$p, object $r): void
    {
        $unidades = max(1, (int) $r->cantidad);
        $costo = (float) $r->monto_facturado;
        $p['renglones']++;
        $p['unidades'] += $unidades;
        $p['afiliados'][trim((string) $r->dni_afiliado)] = true;
        if ($costo > 0) {
            $p['renglones_costo']++;
            $p['unidades_costo'] += $unidades;
            $p['costo'] += $costo;
        }
    }

    private function cerrarPractica(array $p, int $unidadesTotales): array
    {
        return [
            'renglones' => $p['renglones'],
            'unidades' => $p['unidades'],
            'afiliados' => count($p['afiliados']),
            'renglones_costo' => $p['renglones_costo'],
            'porcentaje_con_costo' => $this->porcentaje($p['renglones_costo'], $p['renglones']),
            'costo' => round($p['costo'], 2),
            'costo_unidad' => $p['unidades_costo'] ? round($p['costo'] / $p['unidades_costo'], 2) : null,
            'participacion' => $this->porcentaje($p['unidades'], $unidadesTotales),
        ];
    }
}
