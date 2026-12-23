<?php

namespace App\Http\Controllers\IndicadoresLiquidaciones\Repository;

use Illuminate\Support\Facades\DB;

/**
 * R-00000766: gestión administrativa, facturas y montos liquidados por usuario, sobre las mismas facturas
 * y filtros del tablero. Copiado de OSPF (R-00000742) sin modificaciones ni reseteos de facturas: Alba y
 * OSV no guardan el historial de la factura (tb_facturacion_logs).
 *
 * - La factura y sus importes son de quien cargó su primera liquidación: es la misma fecha que ubica la
 *   factura en el período. Casi todas las liquida una sola persona.
 * - Renglones: liquidaciones por afiliado que cargó cada usuario en esas facturas, aunque no sea el primero.
 * - Días con actividad: días del período en los que el usuario cargó al menos una liquidación. No son
 *   horas trabajadas.
 */
class IndicadoresLiquidacionesGestionRepository extends IndicadoresLiquidacionesAgrupadosRepository
{
    public const GESTIONES = ['liquidadas'];

    /** Facturas de cada usuario para el corte del detalle: [gestion => [cod_usuario => [id_factura => true]]]. */
    private $facturasCorte = [];

    public function getGestion(object $filtros): array
    {
        $facturas = [];
        foreach ($this->facturas($filtros) as $f) {
            $facturas[$f->id_factura] = $f;
        }
        $actividad = $this->actividad(array_keys($facturas), $filtros);

        $usuarios = [];
        $nuevo = fn () => $this->acumulador() + ['renglones' => 0, 'dias' => []];
        $total = $nuevo();
        foreach ($facturas as $id => $f) {
            $usuario = $actividad['primero'][$id] ?? null;
            if ($usuario !== null) {
                $usuarios[$usuario] = $usuarios[$usuario] ?? $nuevo();
                $this->sumar($usuarios[$usuario], $f);
            }
            $this->sumar($total, $f);
        }
        foreach ($actividad['renglones'] as $usuario => $renglones) {
            $usuarios[$usuario] = $usuarios[$usuario] ?? $nuevo();
            $usuarios[$usuario]['renglones'] = $renglones;
            $usuarios[$usuario]['dias'] = $actividad['dias'][$usuario] ?? [];
            $total['renglones'] += $renglones;
        }

        $datos = DB::table('tb_usuarios as u')
            ->leftJoin('tb_perfiles as p', 'p.cod_perfil', '=', 'u.cod_perfil')
            ->whereIn('u.cod_usuario', array_keys($usuarios))
            ->get(['u.cod_usuario', 'u.nombre_apellidos', 'u.email', 'p.nombre_perfil'])
            ->keyBy('cod_usuario');

        $filas = [];
        foreach ($usuarios as $usuario => $u) {
            $dato = $datos[$usuario] ?? null;
            $dias = count($u['dias']);
            $filas[] = [
                'cod_usuario' => $usuario,
                'nombre' => $dato ? (trim((string) $dato->nombre_apellidos) ?: trim((string) $dato->email)) : 'USUARIO ' . $usuario,
                'cuenta' => $dato ? trim((string) $dato->email) : '',
                'perfil' => $dato ? trim((string) $dato->nombre_perfil) : '',
            ] + $this->cerrar($u) + [
                'renglones' => $u['renglones'],
                'dias_actividad' => $dias,
                'facturas_por_dia' => $dias ? round($u['facturas'] / $dias, 1) : null,
                'participacion' => $this->porcentaje($u['facturas'], $total['facturas']),
            ];
        }
        usort($filas, fn ($a, $b) => [$b['facturas'], $b['renglones']] <=> [$a['facturas'], $a['renglones']]);

        $conFacturas = count(array_filter($filas, fn ($f) => $f['facturas'] > 0));

        return [
            'total' => $this->cerrar($total) + [
                'usuarios' => count(array_filter($filas, fn ($f) => $f['renglones'] > 0)),
                'facturas_por_usuario' => $conFacturas ? round($total['facturas'] / $conFacturas, 1) : null,
                'renglones' => $total['renglones'],
                'sin_usuario' => $total['facturas'] - array_sum(array_column($filas, 'facturas')),
            ],
            'filas' => $filas,
        ];
    }

    public function getFacturas(object $filtros, string $indicador, array $corte, int $pagina, int $porPagina): array
    {
        if (isset($corte['usuario'])) {
            $ids = [];
            foreach ($this->facturas($filtros) as $f) {
                $ids[] = $f->id_factura;
            }
            $actividad = $this->actividad($ids, $filtros);
            $this->facturasCorte = ['liquidadas' => []];
            foreach ($actividad['primero'] as $id => $usuario) {
                $this->facturasCorte['liquidadas'][$usuario][$id] = true;
            }
        }

        return parent::getFacturas($filtros, $indicador, $corte, $pagina, $porPagina);
    }

    protected function cumpleCorte(object $f, array $corte): bool
    {
        if (isset($corte['usuario'])) {
            $gestion = $corte['gestion'] ?? 'liquidadas';
            if (!isset($this->facturasCorte[$gestion][$corte['usuario']][$f->id_factura])) {
                return false;
            }
        }

        return parent::cumpleCorte($f, $corte);
    }

    /**
     * Quién liquidó cada factura y qué hizo cada usuario sobre ellas.
     *
     * @return array primero: [id_factura => cod_usuario]; renglones: [cod_usuario => n];
     *               dias: [cod_usuario => [fecha => true]]
     */
    private function actividad(array $ids, object $filtros): array
    {
        $resultado = ['primero' => [], 'renglones' => [], 'dias' => []];
        $primera = [];
        $desde = $filtros->desde . ' 00:00:00';
        $hasta = $filtros->hasta . ' 23:59:59';

        foreach (array_chunk($ids, 2000) as $lote) {
            DB::table('tb_liquidaciones')
                ->whereIn('id_factura', $lote)
                ->orderBy('id_liquidacion')
                ->get(['id_liquidacion', 'id_factura', 'cod_usuario', 'fecha_registra'])
                ->each(function ($l) use (&$resultado, &$primera, $desde, $hasta) {
                    $usuario = (int) $l->cod_usuario;
                    $clave = [$l->fecha_registra, $l->id_liquidacion];
                    if (!isset($primera[$l->id_factura]) || $clave < $primera[$l->id_factura]) {
                        $primera[$l->id_factura] = $clave;
                        $resultado['primero'][$l->id_factura] = $usuario ?: null;
                    }
                    if (!$usuario) {
                        return;
                    }
                    $resultado['renglones'][$usuario] = ($resultado['renglones'][$usuario] ?? 0) + 1;
                    if ($l->fecha_registra >= $desde && $l->fecha_registra <= $hasta) {
                        $resultado['dias'][$usuario][substr($l->fecha_registra, 0, 10)] = true;
                    }
                });
        }
        $resultado['primero'] = array_filter($resultado['primero'], fn ($u) => $u !== null);

        return $resultado;
    }
}
