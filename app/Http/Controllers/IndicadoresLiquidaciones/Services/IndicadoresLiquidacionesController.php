<?php

namespace App\Http\Controllers\IndicadoresLiquidaciones\Services;

use App\Http\Controllers\IndicadoresLiquidaciones\Repository\IndicadoresLiquidacionesAgrupadosRepository;
use App\Http\Controllers\IndicadoresLiquidaciones\Repository\IndicadoresLiquidacionesGestionRepository;
use App\Http\Controllers\IndicadoresLiquidaciones\Repository\IndicadoresLiquidacionesRepository;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * R-00000766: Indicadores de liquidaciones, copiado de OSPF (R-00000742). El mismo código sirve para
 * Alba y OSV: las dos bases tienen las mismas tablas.
 */
class IndicadoresLiquidacionesController extends Controller
{
    // Perfiles (tb_perfiles.cod_perfil) con acceso: Administrador, igual que los demás indicadores
    private const PERFILES = [2];
    private const POR_PAGINA = 25;

    private $repository;

    public function __construct()
    {
        $this->repository = new IndicadoresLiquidacionesGestionRepository();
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
        $request->validate(['agrupacion' => ['required', Rule::in(IndicadoresLiquidacionesAgrupadosRepository::AGRUPACIONES)]]);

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

    public function getGestion(Request $request)
    {
        if (!$this->tieneAcceso()) {
            return $this->sinPermiso();
        }
        $filtros = $this->filtros($request);

        try {
            return response()->json([
                'success' => true,
                'data' => $this->repository->getGestion($filtros),
                'message' => 'Informe de gestión obtenido exitosamente'
            ], 200);
        } catch (\Throwable $th) {
            return $this->error('Error al obtener el informe de gestión', $th);
        }
    }

    public function getFacturas(Request $request)
    {
        if (!$this->tieneAcceso()) {
            return $this->sinPermiso();
        }
        $filtros = $this->filtros($request);
        $request->validate([
            'indicador' => ['required', Rule::in(IndicadoresLiquidacionesRepository::INDICADORES)],
            'prestador' => 'nullable|integer',
            'motivo' => 'nullable|integer',
            'tiempo' => ['nullable', Rule::in(IndicadoresLiquidacionesRepository::TIEMPOS)],
            'agrupacion' => ['nullable', Rule::in(IndicadoresLiquidacionesAgrupadosRepository::AGRUPACIONES)],
            'clave' => 'required_with:agrupacion',
            'usuario' => 'nullable|integer',
            'gestion' => ['nullable', Rule::in(IndicadoresLiquidacionesGestionRepository::GESTIONES)],
            'pagina' => 'nullable|integer|min:1',
            'por_pagina' => 'nullable|integer|min:1|max:100',
        ]);

        $entero = fn ($campo) => $request->filled($campo) ? (int) $request->$campo : null;
        $corte = array_filter([
            'filial' => $request->delegacion,
            'prestador' => $entero('prestador'),
            'motivo' => $entero('motivo'),
            'tiempo' => $request->tiempo,
            'tramo' => $request->tramo,
            'agrupacion' => $request->agrupacion,
            'clave' => $request->filled('clave') ? (string) $request->clave : null,
            'usuario' => $entero('usuario'),
            'gestion' => $request->gestion,
        ], fn ($v) => $v !== null && $v !== '');

        try {
            return response()->json([
                'success' => true,
                'data' => $this->repository->getFacturas(
                    $filtros,
                    $request->indicador,
                    $corte,
                    (int) ($request->pagina ?? 1),
                    (int) ($request->por_pagina ?? self::POR_PAGINA)
                ),
                'message' => 'Facturas obtenidas exitosamente'
            ], 200);
        } catch (\Throwable $th) {
            return $this->error('Error al obtener las facturas', $th);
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
        $request->validate([
            'desde' => 'required|date_format:Y-m-d',
            'hasta' => 'required|date_format:Y-m-d|after_or_equal:desde',
            'filiales' => 'nullable|array',
            'prestadores' => 'nullable|array',
            'estados_pago' => 'nullable|array',
            'estados_pago.*' => Rule::in(IndicadoresLiquidacionesRepository::ESTADOS_PAGO),
        ], [
            'desde.required' => 'Indique la fecha desde',
            'hasta.required' => 'Indique la fecha hasta',
            'hasta.after_or_equal' => 'La fecha hasta no puede ser anterior a la fecha desde',
        ]);

        $lista = fn ($campo) => array_values(array_filter((array) $request->input($campo, []), fn ($v) => $v !== null && $v !== ''));

        return (object) [
            'desde' => $request->desde,
            'hasta' => $request->hasta,
            'filiales' => array_map('intval', $lista('filiales')),
            'prestadores' => array_map('intval', $lista('prestadores')),
            'estados_pago' => $lista('estados_pago'),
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
            'message' => 'No cuenta con permisos para ver los indicadores de liquidaciones'
        ], 403);
    }

    private function error(string $mensaje, \Throwable $th)
    {
        return response()->json(['success' => false, 'message' => $mensaje . ': ' . $th->getMessage()], 500);
    }
}
