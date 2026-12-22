<?php

namespace App\Http\Controllers\PrestacionesMedicas\Services;

use App\Http\Controllers\PrestacionesMedicas\Repository\IndicadoresAgrupadosRepository;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * R-00000756: Indicadores Prestacionales (copia del de OSPF, sin tiempos ni gestión). Mismo código para Alba y OSV.
 */
class IndicadoresPrestacionalesController extends Controller
{
    // Perfiles (tb_perfiles.cod_perfil) con acceso: solo Administrador
    private const PERFILES = [2];
    private const POR_PAGINA = 25;

    private $repository;

    public function __construct()
    {
        $this->repository = new IndicadoresAgrupadosRepository();
    }

    public function getInforme(Request $request)
    {
        if (!$this->tieneAcceso()) {
            return $this->sinPermiso();
        }
        $filtros = $this->filtros($request);

        try {
            return response()->json([
                'success' => true,
                'data' => $this->repository->getInforme($filtros),
                'message' => 'Indicadores obtenidos exitosamente'
            ], 200);
        } catch (\Throwable $th) {
            return $this->error('Error al obtener los indicadores', $th);
        }
    }

    public function getEconomico(Request $request)
    {
        if (!$this->tieneAcceso()) {
            return $this->sinPermiso();
        }
        $filtros = $this->filtros($request);
        $request->validate(['agrupacion' => ['required', Rule::in(IndicadoresAgrupadosRepository::AGRUPACIONES)]]);

        try {
            return response()->json([
                'success' => true,
                'data' => $this->repository->getEconomico($filtros, $request->agrupacion),
                'message' => 'Informe económico obtenido exitosamente'
            ], 200);
        } catch (\Throwable $th) {
            return $this->error('Error al obtener el informe económico', $th);
        }
    }

    public function getDemanda(Request $request)
    {
        if (!$this->tieneAcceso()) {
            return $this->sinPermiso();
        }
        $filtros = $this->filtros($request);

        try {
            return response()->json([
                'success' => true,
                'data' => $this->repository->getDemanda($filtros),
                'message' => 'Informe de demanda obtenido exitosamente'
            ], 200);
        } catch (\Throwable $th) {
            return $this->error('Error al obtener el informe de demanda', $th);
        }
    }

    public function getTramites(Request $request)
    {
        if (!$this->tieneAcceso()) {
            return $this->sinPermiso();
        }
        $filtros = $this->filtros($request);
        $request->validate([
            'indicador' => ['required', Rule::in(IndicadoresAgrupadosRepository::INDICADORES)],
            'agrupacion' => ['nullable', Rule::in(IndicadoresAgrupadosRepository::AGRUPACIONES)],
            'clave' => 'required_with:agrupacion',
            'pagina' => 'nullable|integer|min:1',
            'por_pagina' => 'nullable|integer|min:1|max:100',
        ]);

        try {
            return response()->json([
                'success' => true,
                'data' => $this->repository->getTramites(
                    $filtros,
                    $request->indicador,
                    [
                        'filial' => $request->delegacion,
                        'agrupacion' => $request->agrupacion,
                        'clave' => $request->clave,
                    ],
                    (int) ($request->pagina ?? 1),
                    (int) ($request->por_pagina ?? self::POR_PAGINA)
                ),
                'message' => 'Trámites obtenidos exitosamente'
            ], 200);
        } catch (\Throwable $th) {
            return $this->error('Error al obtener los trámites', $th);
        }
    }

    public function getCatalogos()
    {
        if (!$this->tieneAcceso()) {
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
        // Con un año de trámites no alcanzan los 128 MB por defecto
        ini_set('memory_limit', '512M');

        $listas = ['filiales', 'estados', 'tipos_tramite', 'prioridades', 'usuarios', 'tipos_beneficiario', 'especialidades'];
        $request->validate([
            'desde' => 'required|date_format:Y-m-d',
            'hasta' => 'required|date_format:Y-m-d|after_or_equal:desde',
            'edad_desde' => 'nullable|integer|min:0',
            'edad_hasta' => 'nullable|integer|min:0',
            'importe_desde' => 'nullable|numeric|min:0',
            'importe_hasta' => 'nullable|numeric|min:0',
            'practica' => 'nullable|integer',
        ] + array_fill_keys($listas, 'nullable|array'), [
            'desde.required' => 'Indique la fecha desde',
            'hasta.required' => 'Indique la fecha hasta',
            'hasta.after_or_equal' => 'La fecha hasta no puede ser anterior a la fecha desde',
        ]);

        $numero = fn ($campo) => $request->filled($campo) ? $request->$campo + 0 : null;
        $filtros = [
            'desde' => $request->desde,
            'hasta' => $request->hasta,
            'edad_desde' => $numero('edad_desde'),
            'edad_hasta' => $numero('edad_hasta'),
            'importe_desde' => $numero('importe_desde'),
            'importe_hasta' => $numero('importe_hasta'),
            'practica' => $numero('practica'),
        ];
        // Los tipos de beneficiario son códigos de texto; el resto, números
        foreach ($listas as $lista) {
            $valores = array_values(array_filter((array) $request->input($lista, []), fn ($v) => $v !== null && $v !== ''));
            $filtros[$lista] = $lista === 'tipos_beneficiario' ? $valores : array_map('intval', $valores);
        }

        return (object) $filtros;
    }

    private function tieneAcceso(): bool
    {
        return in_array((int) Auth::user()?->cod_perfil, self::PERFILES, true);
    }

    private function sinPermiso()
    {
        return response()->json([
            'success' => false,
            'message' => 'No cuenta con permisos para ver los indicadores prestacionales'
        ], 403);
    }

    private function error(string $mensaje, \Throwable $th)
    {
        return response()->json(['success' => false, 'message' => $mensaje . ': ' . $th->getMessage()], 500);
    }
}
