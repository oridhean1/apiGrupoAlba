<?php

namespace App\Http\Controllers\liquidaciones;

use App\Http\Controllers\liquidaciones\repository\LiqHospitalariasRepository;
use App\Imports\LiquidacionesHospitalariasLector;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;

/**
 * Liquidaciones Hospitalarias (R-00000368): importar el Excel "Débitos Modelo Exportación", consultar y exportar.
 */
class LiqHospitalariasController extends Controller
{
    private const FILTROS = [
        'prestador', 'nro_factura', 'afiliado', 'dni', 'practica', 'fecha', 'origen',
        'periodo_liquidacion', 'tipo_regimen', 'periodo_prestacion', 'nro_pedido',
    ];

    public function postImportar(LiqHospitalariasRepository $repo, Request $request)
    {
        if (!$request->hasFile('file')) {
            return response()->json(['message' => 'Seleccione un archivo a importar.'], 409);
        }
        $archivo = $request->file('file');
        if (!in_array(strtolower($archivo->getClientOriginalExtension()), ['xls', 'xlsx'], true)) {
            return response()->json(['message' => 'Solo se aceptan archivos Excel (.xls / .xlsx).'], 409);
        }

        $lector = new LiquidacionesHospitalariasLector();
        try {
            $lector->leer($archivo->getRealPath());
        } catch (\Throwable $e) {
            Log::error('R-00000368 importar liquidaciones hospitalarias: ' . $e->getMessage());
            return response()->json(['message' => 'No se pudo leer el archivo. Verifique que sea el Excel del modelo de exportación.'], 409);
        }

        if (!empty($lector->errores)) {
            $mostrar = array_slice($lector->errores, 0, 15);
            $resto = count($lector->errores) - count($mostrar);
            return response()->json([
                'message' => 'No se importó nada. Corrija el archivo:<br>' . implode('<br>', array_map('e', $mostrar))
                    . ($resto > 0 ? "<br>... y {$resto} errores más." : ''),
            ], 409);
        }

        $borradas = $repo->reemplazarPedidos($lector->filas);
        $pedidos = array_values(array_unique(array_column($lector->filas, 'nro_pedido')));

        return response()->json([
            'message' => 'Se importaron ' . count($lector->filas) . ' prestaciones del pedido ' . implode(', ', $pedidos) . '.'
                . ($borradas > 0 ? " Se reemplazaron {$borradas} prestaciones cargadas anteriormente." : ''),
            'pedidos' => $pedidos,
            'importadas' => count($lector->filas),
            'reemplazadas' => $borradas,
            'hojas' => $lector->resumenHojas,
        ], 200);
    }

    public function getListar(LiqHospitalariasRepository $repo, Request $request)
    {
        $porPagina = min(max((int) $request->input('per_page', 15), 1), 200);
        $pagina = max((int) $request->input('page', 1), 1);

        return response()->json($repo->listar($request->only(self::FILTROS), $porPagina, $pagina), 200);
    }

    public function getExportarDetalle(LiqHospitalariasRepository $repo, Request $request)
    {
        return response()->json($repo->detalle($request->only(self::FILTROS)), 200);
    }

    public function getExportarSintesis(LiqHospitalariasRepository $repo, Request $request)
    {
        return response()->json($repo->sintesis($request->only(self::FILTROS)), 200);
    }

    public function getCombos(LiqHospitalariasRepository $repo)
    {
        return response()->json($repo->combos(), 200);
    }
}
