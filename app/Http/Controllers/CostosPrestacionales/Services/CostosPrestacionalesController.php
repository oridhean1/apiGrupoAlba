<?php

namespace App\Http\Controllers\CostosPrestacionales\Services;

use App\Http\Controllers\CostosPrestacionales\Repository\CostosPrestacionalesRepository;
use App\Http\Controllers\CostosPrestacionales\Repository\MatrizCostosRepository;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;

/**
 * R-00000755: Costos prestacionales (copia del de OSPF, por obra social). Mismo código para Alba y OSV.
 */
class CostosPrestacionalesController extends Controller
{
    // Perfiles (tb_perfiles.cod_perfil) con acceso: solo Administrador
    private const PERFILES = [2];
    private const ZONA_HORARIA = 'America/Argentina/Buenos_Aires';

    private $repository;

    public function __construct()
    {
        $this->repository = new CostosPrestacionalesRepository();
    }

    /** Obras sociales para elegir y período por defecto: los últimos cuatro meses cerrados. */
    public function getFiltros()
    {
        if (!$this->tieneAcceso()) {
            return $this->sinPermiso();
        }

        try {
            $hoy = Carbon::now(self::ZONA_HORARIA);

            return response()->json([
                'success' => true,
                'data' => [
                    'obras_sociales' => $this->repository->getObrasSociales(),
                    'desde' => $hoy->copy()->subMonthsNoOverflow(4)->format('Y-m'),
                    'hasta' => $hoy->copy()->subMonthNoOverflow()->format('Y-m'),
                    'max_meses' => CostosPrestacionalesRepository::MAX_MESES,
                ],
                'message' => 'Filtros obtenidos exitosamente'
            ], 200);
        } catch (\Throwable $th) {
            return $this->error('Error al obtener los filtros', $th);
        }
    }

    public function getResumen(Request $request)
    {
        if (!$this->tieneAcceso()) {
            return $this->sinPermiso();
        }
        $filtros = $this->filtros($request);
        if (is_string($filtros)) {
            return $this->invalido($filtros);
        }

        try {
            return response()->json([
                'success' => true,
                'data' => $this->repository->getResumen($filtros),
                'message' => 'Costos prestacionales obtenidos exitosamente'
            ], 200);
        } catch (\Throwable $th) {
            return $this->error('Error al calcular los costos prestacionales', $th);
        }
    }

    /** Excel con el detalle completo, con los filtros de la pantalla. */
    public function getExportar(Request $request)
    {
        if (!$this->tieneAcceso()) {
            return $this->sinPermiso();
        }
        $filtros = $this->filtros($request);
        if (is_string($filtros)) {
            return $this->invalido($filtros);
        }

        try {
            $archivo = (new MatrizCostosRepository($this->repository))->generar($filtros);

            return response()
                ->download($archivo, 'costos_prestacionales_' . $filtros->meses[0] . '_a_' . end($filtros->meses) . '.xlsx', [
                    'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                ])
                ->deleteFileAfterSend(true);
        } catch (\Throwable $th) {
            return $this->error('Error al generar el Excel', $th);
        }
    }

    /**
     * desde y hasta: AAAA-MM, hasta 12 meses y sin pasar del mes actual. obras_sociales: ids
     * separados por coma; vacío = todas. Devuelve el mensaje de error si algún filtro no es válido.
     *
     * @return object|string
     */
    private function filtros(Request $request)
    {
        // Se recorre el consumo de todo el padrón: con un año no alcanzan los 128 MB por defecto
        ini_set('memory_limit', '512M');
        set_time_limit(300);

        $desde = (string) $request->input('desde', '');
        $hasta = (string) $request->input('hasta', '');
        $formato = '/^20\d{2}-(0[1-9]|1[0-2])$/';
        if (!preg_match($formato, $desde) || !preg_match($formato, $hasta)) {
            return 'Los meses deben tener formato AAAA-MM';
        }
        if ($desde > $hasta) {
            return 'El mes "desde" no puede ser posterior al mes "hasta"';
        }
        if ($hasta > Carbon::now(self::ZONA_HORARIA)->format('Y-m')) {
            return 'El período no puede terminar después del mes actual';
        }

        $inicio = Carbon::parse($desde . '-01');
        $fin = Carbon::parse($hasta . '-01')->endOfMonth();
        $meses = [];
        for ($mes = $inicio->copy(); $mes->lte($fin); $mes->addMonth()) {
            $meses[] = $mes->format('Y-m');
        }
        if (count($meses) > CostosPrestacionalesRepository::MAX_MESES) {
            return 'El período no puede superar los ' . CostosPrestacionalesRepository::MAX_MESES . ' meses';
        }

        $obras = array_values(array_unique(array_filter(array_map('intval', explode(',', (string) $request->input('obras_sociales', ''))))));
        if (array_diff($obras, array_column($this->repository->getObrasSociales(), 'id'))) {
            return 'Alguna de las obras sociales elegidas no existe';
        }

        return (object) [
            'desde' => $inicio->format('Y-m-d'),
            'hasta' => $fin->format('Y-m-d'),
            'meses' => $meses,
            'obras_sociales' => $obras,
        ];
    }

    private function tieneAcceso(): bool
    {
        return in_array((int) Auth::user()?->cod_perfil, self::PERFILES, true);
    }

    private function sinPermiso()
    {
        return response()->json([
            'success' => false,
            'message' => 'No cuenta con permisos para ver los costos prestacionales'
        ], 403);
    }

    private function invalido(string $mensaje)
    {
        return response()->json(['success' => false, 'message' => $mensaje], 422);
    }

    private function error(string $mensaje, \Throwable $th)
    {
        return response()->json(['success' => false, 'message' => $mensaje . ': ' . $th->getMessage()], 500);
    }
}
