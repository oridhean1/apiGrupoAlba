<?php

namespace App\Http\Controllers\SuperIntendencia\Services;

use App\Exports\ResolucionSuper\MapaDemograficoExport;
use App\Http\Controllers\SuperIntendencia\Repository\MapaDemograficoRepository;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Mapa demográfico (R-00000765, copiado de OSPF sin la parte sindical). Sirve a Alba y a OSV:
 * usa solo tablas que existen en las dos bases.
 */
class MapaDemograficoController extends Controller
{
    /** tb_perfiles: Administrador. Único perfil con acceso al mapa demográfico. */
    private const PERFIL_ADMINISTRADOR = 2;

    private $mapaRepository;

    public function __construct()
    {
        $this->mapaRepository = new MapaDemograficoRepository();
    }

    /**
     * Super padrones disponibles para el selector, del más reciente al más antiguo.
     */
    public function getPeriodos()
    {
        if (!$this->esAdministrador()) {
            return $this->sinPermiso();
        }

        try {
            return response()->json([
                'success' => true,
                'data' => $this->mapaRepository->getPeriodos(),
                'message' => 'Períodos obtenidos exitosamente'
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener los períodos del super padrón: ' . $th->getMessage()
            ], 500);
        }
    }

    /**
     * Datos del mapa demográfico del padrón, el origen y los filtros pedidos, para mostrar en pantalla.
     */
    public function getMapaDemografico(Request $request)
    {
        if (!$this->esAdministrador()) {
            return $this->sinPermiso();
        }

        $origen = $this->getOrigen($request);
        if (!$origen) {
            return $this->origenInvalido();
        }

        try {
            $padron = $this->getPadron($request);
            if (!$padron) {
                return response()->json(['success' => false, 'message' => 'No hay super padrón importado para el período pedido'], 404);
            }

            return response()->json([
                'success' => true,
                'data' => $this->mapaRepository->getDatos($padron, $this->getFiltros($request), MapaDemograficoRepository::TOP_LOCALIDADES, $origen),
                'message' => 'Mapa demográfico obtenido exitosamente'
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener el mapa demográfico: ' . $th->getMessage()
            ], 500);
        }
    }

    /**
     * Libro Excel con los mismos bloques de la pantalla y todas las localidades.
     */
    public function getExportarExcel(Request $request)
    {
        if (!$this->esAdministrador()) {
            return $this->sinPermiso();
        }

        $origen = $this->getOrigen($request);
        if (!$origen) {
            return $this->origenInvalido();
        }

        try {
            $padron = $this->getPadron($request);
            if (!$padron) {
                return response()->json(['success' => false, 'message' => 'No hay super padrón importado para el período pedido'], 404);
            }

            $datos = $this->mapaRepository->getDatos($padron, $this->getFiltros($request), null, $origen);
            $export = new MapaDemograficoExport($datos);

            $fecha = Carbon::now('America/Argentina/Buenos_Aires')->format('Ymd_His');
            $nombreArchivo = 'mapa_demografico_' . str_replace('/', '', $padron) . "_{$origen}_{$fecha}.xlsx";

            return Excel::download($export, $nombreArchivo, \Maatwebsite\Excel\Excel::XLSX);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'message' => 'Error al generar el Excel del mapa demográfico: ' . $th->getMessage()
            ], 500);
        }
    }

    /**
     * Padrón pedido (mm/aaaa) si existe; sin parámetro, el último importado.
     */
    private function getPadron(Request $request): ?string
    {
        $periodos = $this->mapaRepository->getPeriodos();
        $pedido = $request->input('periodo');

        if ($pedido === null || $pedido === '') {
            return $periodos[0] ?? null;
        }

        return in_array($pedido, $periodos, true) ? $pedido : null;
    }

    /**
     * Padrón del que sale la población; sin parámetro, el super padrón. Null si no es válido.
     */
    private function getOrigen(Request $request): ?string
    {
        $origen = $request->input('origen', MapaDemograficoRepository::ORIGEN_SUPER);

        return in_array($origen, [MapaDemograficoRepository::ORIGEN_SUPER, MapaDemograficoRepository::ORIGEN_CYGNUS], true) ? $origen : null;
    }

    private function origenInvalido()
    {
        return response()->json([
            'success' => false,
            'message' => 'El origen de datos debe ser el padrón de la Superintendencia o el padrón Cygnus'
        ], 400);
    }

    private function getFiltros(Request $request): array
    {
        $idProvincia = $request->input('idProvincia');
        $condicion = $request->input('condicion');
        $parentesco = $request->input('parentesco');

        return [
            'idProvincia' => $idProvincia === null || $idProvincia === '' ? null : (int)$idProvincia,
            'condicion' => $condicion === null || $condicion === '' ? null : (string)$condicion,
            'parentesco' => in_array($parentesco, ['titular', 'familiar'], true) ? $parentesco : null,
        ];
    }

    private function esAdministrador(): bool
    {
        return (int)Auth::user()->cod_perfil === self::PERFIL_ADMINISTRADOR;
    }

    private function sinPermiso()
    {
        return response()->json([
            'success' => false,
            'message' => 'No tiene permisos para acceder a las resoluciones de la Superintendencia'
        ], 403);
    }
}
