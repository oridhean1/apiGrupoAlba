<?php

namespace App\Http\Controllers\liquidaciones\repository;

use App\Models\liquidaciones\LiqHospitalariaEntity;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Liquidaciones Hospitalarias (R-00000368): prestaciones importadas desde el Excel "Débitos Modelo Exportación".
 */
class LiqHospitalariasRepository
{
    /**
     * Reemplaza los pedidos que trae el archivo: borra lo que había de cada NRO_PEDIDO y carga las filas nuevas.
     * Devuelve cuántas filas anteriores se borraron.
     */
    public function reemplazarPedidos(array $filas): int
    {
        $pedidos = array_values(array_unique(array_column($filas, 'nro_pedido')));
        $usuario = Auth::user()?->cod_usuario;
        $fecha = Carbon::now('America/Argentina/Buenos_Aires')->format('Y-m-d H:i:s');

        return DB::transaction(function () use ($filas, $pedidos, $usuario, $fecha) {
            $borradas = LiqHospitalariaEntity::whereIn('nro_pedido', $pedidos)->delete();

            foreach (array_chunk($filas, 500) as $lote) {
                LiqHospitalariaEntity::insert(array_map(fn ($f) => $f + [
                    'cod_usuario' => $usuario,
                    'fecha_importacion' => $fecha,
                ], $lote));
            }

            return $borradas;
        });
    }

    public function listar(array $filtros, int $porPagina, int $pagina): array
    {
        $query = $this->filtrar($filtros);
        $total = (clone $query)->count();
        $totalImporte = (float) (clone $query)->sum('imp_gasto');

        $data = $query
            ->orderByDesc('nro_pedido')
            ->orderBy('pres_gasto')
            ->orderBy('comp_gasto')
            ->orderBy('id_liq_hospitalaria')
            ->offset(($pagina - 1) * $porPagina)
            ->limit($porPagina)
            ->get();

        return [
            'data' => $data,
            'total' => $total,
            'total_importe' => round($totalImporte, 2),
        ];
    }

    /** Todas las filas filtradas, para la exportación de detalle. */
    public function detalle(array $filtros)
    {
        return $this->filtrar($filtros)
            ->orderByDesc('nro_pedido')
            ->orderBy('hoja')
            ->orderBy('id_liq_hospitalaria')
            ->get();
    }

    /** Síntesis: total por pedido, prestador y factura. */
    public function sintesis(array $filtros)
    {
        return $this->filtrar($filtros)
            ->select(
                'nro_pedido',
                'pres_gasto',
                'comp_gasto',
                'origen',
                'tipo_regimen',
                'periodo_liquidacion',
                DB::raw('COUNT(*) as cantidad_prestaciones'),
                DB::raw('SUM(imp_gasto) as total_importe')
            )
            ->groupBy('nro_pedido', 'pres_gasto', 'comp_gasto', 'origen', 'tipo_regimen', 'periodo_liquidacion')
            ->orderByDesc('nro_pedido')
            ->orderBy('pres_gasto')
            ->orderBy('comp_gasto')
            ->get();
    }

    /** Valores para los desplegables de filtros. */
    public function combos(): array
    {
        return [
            'prestadores' => LiqHospitalariaEntity::whereNotNull('pres_gasto')->distinct()->orderBy('pres_gasto')->pluck('pres_gasto'),
            'origenes' => LiqHospitalariaEntity::whereNotNull('origen')->distinct()->orderBy('origen')->pluck('origen'),
        ];
    }

    private function filtrar(array $f)
    {
        $query = LiqHospitalariaEntity::query();
        $valor = fn (string $k) => isset($f[$k]) && trim((string) $f[$k]) !== '' ? trim((string) $f[$k]) : null;
        $like = fn (string $texto) => '%' . addcslashes($texto, '%_\\') . '%';

        if ($v = $valor('prestador')) {
            $query->where('pres_gasto', $v);
        }
        if ($v = $valor('nro_factura')) {
            $query->where('comp_gasto', 'LIKE', $like($v));
        }
        if ($v = $valor('afiliado')) {
            $query->where('afil_gasto', 'LIKE', $like($v));
        }
        if ($v = $valor('dni')) {
            $query->where(fn ($q) => $q->where('nrodoc', $v)->orWhere('nro_cuil', $v));
        }
        if ($v = $valor('practica')) {
            $query->where('practica', 'LIKE', $like($v));
        }
        if ($v = $valor('fecha')) {
            $query->whereDate('cmp_fecha', $v);
        }
        if ($v = $valor('origen')) {
            $query->where('origen', $v);
        }
        if ($v = $valor('periodo_liquidacion')) {
            $query->where('periodo_liquidacion', $v);
        }
        if ($v = $valor('tipo_regimen')) {
            $query->where('tipo_regimen', $v);
        }
        if ($v = $valor('periodo_prestacion')) {
            $query->where('periodo_prestacion', $v);
        }
        if ($v = $valor('nro_pedido')) {
            $query->where('nro_pedido', $v);
        }

        return $query;
    }
}
