<?php

namespace App\Http\Controllers\Internaciones\Services;

use App\Http\Controllers\Internaciones\Repository\IndicadoresInternacionesRepository;
use App\Http\Controllers\Internaciones\Repository\InformesInternacionesRepository;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * R-00000757: Indicadores de Internaciones, copiado de OSPF (R-00000741).
 */
class IndicadoresInternacionesController extends Controller
{
    // Perfiles (tb_perfiles.cod_perfil) con acceso: Administrador
    private const PERFILES = [2];
    // Auditor: solo el censo
    private const PERFILES_CENSO = [5];
    private const DIAS_PROLONGADA = 15;

    private $repository;
    private $informes;

    public function __construct()
    {
        $this->repository = new IndicadoresInternacionesRepository();
        $this->informes = new InformesInternacionesRepository();
    }

    public function getTablero(Request $request)
    {
        if (!$this->tieneAcceso()) {
            return $this->sinPermiso();
        }
        $filtros = $this->filtros($request);

        try {
            return response()->json([
                'success' => true,
                'data' => $this->repository->getTablero($filtros),
                'message' => 'Indicadores obtenidos exitosamente'
            ], 200);
        } catch (\Throwable $th) {
            return $this->error('Error al obtener los indicadores', $th);
        }
    }

    public function getCenso(Request $request)
    {
        if (!$this->tieneAcceso(true)) {
            return $this->sinPermiso();
        }
        $filtros = $this->filtros($request);
        $request->validate(['fecha' => 'required|date_format:Y-m-d'], ['fecha.required' => 'Indique la fecha del censo']);

        try {
            return response()->json([
                'success' => true,
                'data' => $this->repository->getCenso($filtros, $request->fecha),
                'message' => 'Censo obtenido exitosamente'
            ], 200);
        } catch (\Throwable $th) {
            return $this->error('Error al obtener el censo', $th);
        }
    }

    public function getDetalle(Request $request)
    {
        if (!$this->tieneAcceso()) {
            return $this->sinPermiso();
        }
        $filtros = $this->filtros($request);
        $request->validate([
            'indicador' => ['required', Rule::in(IndicadoresInternacionesRepository::INDICADORES)],
            'agrupacion' => ['nullable', Rule::in(IndicadoresInternacionesRepository::AGRUPACIONES)],
            'clave' => 'required_with:agrupacion',
        ]);

        try {
            return response()->json([
                'success' => true,
                'data' => $this->repository->getDetalle($filtros, $request->indicador, $request->agrupacion, $request->clave),
                'message' => 'Internaciones obtenidas exitosamente'
            ], 200);
        } catch (\Throwable $th) {
            return $this->error('Error al obtener las internaciones', $th);
        }
    }

    /** Informe por delegación, institución o tipo de internación. */
    public function getInforme(Request $request)
    {
        if (!$this->tieneAcceso()) {
            return $this->sinPermiso();
        }
        $filtros = $this->filtros($request);
        $request->validate([
            'agrupacion' => ['required', Rule::in(InformesInternacionesRepository::INFORMES)],
            'comparar' => ['nullable', Rule::in(InformesInternacionesRepository::COMPARACIONES)],
        ]);

        try {
            return response()->json([
                'success' => true,
                'data' => $this->informes->getGrupos($filtros, $request->agrupacion, $request->comparar ?? 'anterior'),
                'message' => 'Informe obtenido exitosamente'
            ], 200);
        } catch (\Throwable $th) {
            return $this->error('Error al obtener el informe', $th);
        }
    }

    public function getPermanencia(Request $request)
    {
        if (!$this->tieneAcceso()) {
            return $this->sinPermiso();
        }
        $filtros = $this->filtros($request);

        try {
            return response()->json([
                'success' => true,
                'data' => $this->informes->getPermanencia($filtros),
                'message' => 'Informe obtenido exitosamente'
            ], 200);
        } catch (\Throwable $th) {
            return $this->error('Error al obtener el informe de permanencia', $th);
        }
    }

    public function getCatalogos()
    {
        if (!$this->tieneAcceso(true)) {
            return $this->sinPermiso();
        }

        try {
            return response()->json([
                'success' => true,
                'data' => $this->repository->getCatalogos(),
                'message' => 'Filtros obtenidos exitosamente'
            ], 200);
        } catch (\Throwable $th) {
            return $this->error('Error al obtener los filtros', $th);
        }
    }

    private function filtros(Request $request): object
    {
        $listas = [
            'filiales', 'prestadores', 'auditores', 'usuarios', 'tipos_internacion', 'estados', 'diagnosticos', 'tipos_egreso',
            'planes', 'tipos_beneficiario',
        ];
        $request->validate([
            'desde' => 'required|date_format:Y-m-d',
            'hasta' => 'required|date_format:Y-m-d|after_or_equal:desde',
            'criterio' => ['nullable', Rule::in(IndicadoresInternacionesRepository::CRITERIOS)],
            'estado_hospitalario' => ['nullable', Rule::in(IndicadoresInternacionesRepository::ESTADOS_HOSPITALARIOS)],
            'prorrogas' => 'nullable|in:0,1',
            'edad_desde' => 'nullable|integer|min:0',
            'edad_hasta' => 'nullable|integer|min:0',
            'dias_desde' => 'nullable|integer|min:0',
            'dias_hasta' => 'nullable|integer|min:0',
            'dias_prolongada' => 'nullable|integer|min:1',
            'profesional' => 'nullable|string|max:200',
            'afiliado' => 'nullable|string|max:150',
        ] + array_fill_keys($listas, 'nullable|array'), [
            'desde.required' => 'Indique la fecha desde',
            'hasta.required' => 'Indique la fecha hasta',
            'hasta.after_or_equal' => 'La fecha hasta no puede ser anterior a la fecha desde',
        ]);

        $numero = fn ($campo) => $request->filled($campo) ? (int) $request->$campo : null;
        $texto = fn ($campo) => $request->filled($campo) ? trim($request->$campo) : null;
        $filtros = [
            'desde' => $request->desde,
            'hasta' => $request->hasta,
            'criterio' => $request->criterio ?? 'ingreso',
            'estado_hospitalario' => $request->estado_hospitalario,
            'prorrogas' => $numero('prorrogas'),
            'edad_desde' => $numero('edad_desde'),
            'edad_hasta' => $numero('edad_hasta'),
            'dias_desde' => $numero('dias_desde'),
            'dias_hasta' => $numero('dias_hasta'),
            'dias_prolongada' => $numero('dias_prolongada') ?? self::DIAS_PROLONGADA,
            'profesional' => $texto('profesional'),
            'afiliado' => $texto('afiliado'),
        ];
        // Planes y tipos de beneficiario son códigos de texto; el resto, números
        foreach ($listas as $lista) {
            $valores = array_values(array_filter((array) $request->input($lista, []), fn ($v) => $v !== null && $v !== ''));
            $filtros[$lista] = in_array($lista, ['planes', 'tipos_beneficiario'], true) ? $valores : array_map('intval', $valores);
        }

        return (object) $filtros;
    }

    private function tieneAcceso(bool $censo = false): bool
    {
        $perfiles = $censo ? [...self::PERFILES, ...self::PERFILES_CENSO] : self::PERFILES;

        return in_array((int) Auth::user()?->cod_perfil, $perfiles, true);
    }

    private function sinPermiso()
    {
        return response()->json([
            'success' => false,
            'message' => 'No cuenta con permisos para ver los indicadores de internaciones'
        ], 403);
    }

    private function error(string $mensaje, \Throwable $th)
    {
        return response()->json(['success' => false, 'message' => $mensaje . ': ' . $th->getMessage()], 500);
    }
}
