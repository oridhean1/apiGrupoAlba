<?php

namespace App\Http\Controllers\Internaciones\Repository;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * R-00000757: informes de internaciones por delegación, institución, tipo y permanencia, copiado de OSPF (R-00000741).
 *
 * Usa las mismas internaciones y condiciones que el tablero, para que los totales coincidan.
 */
class InformesInternacionesRepository extends IndicadoresInternacionesRepository
{
    public const INFORMES = ['delegacion', 'institucion', 'tipo'];
    public const COMPARACIONES = ['anterior', 'anio'];

    /** Desde este mes se cargan las internaciones en el sistema (Alba y OSV): un período anterior no es comparable. */
    private const INICIO_DATOS = '2024-11-01';
    private const APERTURAS = ['tipo', 'diagnostico', 'tipo_egreso'];

    public function getGrupos(object $filtros, string $agrupacion, string $comparar): array
    {
        $internaciones = iterator_to_array($this->internaciones($filtros, $this->hoy), false);
        $medias = $this->mediasPorTipo($internaciones, $filtros);
        $total = $this->metricas($internaciones, $filtros, $medias);

        $grupos = [];
        foreach ($this->separar($internaciones, $agrupacion) as $nombre => $propias) {
            $fila = $this->metricas($propias, $filtros, $medias);
            if ($agrupacion === 'institucion') {
                $fila['aperturas'] = $this->aperturas($propias, $filtros);
            }
            $grupos[$nombre] = $fila;
        }
        if ($agrupacion === 'tipo') {
            // Los tipos que todavía no tienen internaciones también se informan
            foreach ($this->tiposVigentes($filtros) as $tipo) {
                $grupos[$tipo] = $grupos[$tipo] ?? $this->metricas([], $filtros, $medias);
            }
        }

        $comparacion = null;
        if ($agrupacion === 'delegacion') {
            $comparacion = $this->periodoDeComparacion($filtros, $comparar);
            [$grupos, $total] = $this->conPoblacion($grupos, $total, $filtros);
            if ($comparacion) {
                $previos = (object) array_merge((array) $filtros, $comparacion);
                [$anteriores, $totalAnterior] = $this->conPoblacion(
                    array_map(fn ($propias) => $this->metricas($propias, $previos, []), $this->separar($internaciones, $agrupacion)),
                    $this->metricas($internaciones, $previos, []),
                    $previos
                );
                foreach ($grupos as $nombre => $fila) {
                    $grupos[$nombre] = $this->comparar($fila, $anteriores[$nombre]);
                }
                $total = $this->comparar($total, $totalAnterior);
            }
        }

        $filas = [];
        foreach ($grupos as $nombre => $fila) {
            if ($agrupacion === 'tipo' || $this->tieneDatos($fila)) {
                $filas[] = ['nombre' => (string) $nombre] + $fila + [
                    'participacion' => $total['total'] ? round($fila['total'] * 100 / $total['total'], 1) : null,
                ];
            }
        }
        usort($filas, fn ($a, $b) => [$b['total'], $a['nombre']] <=> [$a['total'], $b['nombre']]);

        return [
            'agrupacion' => $agrupacion,
            'comparacion' => $comparacion,
            'filas' => $filas,
            'total' => ['nombre' => 'Total'] + $total + ['participacion' => $total['total'] ? 100 : null],
        ];
    }

    public function getPermanencia(object $filtros): array
    {
        $internaciones = iterator_to_array($this->internaciones($filtros, $this->hoy), false);
        $resumen = $this->metricas($internaciones, $filtros, []);
        $activas = [];
        $tramos = [];
        $sumar = function (int $dias, string $campo) use (&$tramos) {
            $tramos[$dias] = $tramos[$dias] ?? ['dias' => $dias, 'finalizadas' => 0, 'activas' => 0];
            $tramos[$dias][$campo]++;
        };
        $diferencia = 0;
        $maxima = null;
        $sinCobertura = 0;

        foreach ($internaciones as $i) {
            if ($this->cumple($i, 'internados', $filtros)) {
                $activas[] = $i->dias;
                $sumar($i->dias, 'activas');
            }
            if (!$this->cumple($i, 'total', $filtros)) {
                continue;
            }
            if ($i->dias_autorizados !== null) {
                $diferencia += $i->dias_solicitados - $i->dias_autorizados;
            }
            $sinCobertura += $i->dias_sin_cobertura ?? 0;
            if ($this->cumple($i, 'finalizadas', $filtros)) {
                $sumar($i->dias, 'finalizadas');
                $maxima = max($maxima ?? 0, $i->dias);
            }
        }
        ksort($tramos);
        $propias = $resumen['total'] - $resumen['prorrogas'];

        return [
            'resumen' => $resumen + [
                'dias_diferencia' => $diferencia,
                'dias_sin_cobertura' => $sinCobertura,
                'permanencia_maxima' => $maxima,
                'permanencia_activas' => $activas ? round(array_sum($activas) / count($activas), 1) : null,
                'prorrogas_por_internacion' => $propias ? round($resumen['prorrogas'] / $propias, 2) : null,
            ],
            // Cantidad de internaciones por cada duración: los rangos los arma la pantalla, porque son configurables
            'tramos' => array_values($tramos),
        ];
    }

    private function separar(array $internaciones, string $agrupacion): array
    {
        $grupos = [];
        foreach ($internaciones as $i) {
            $grupos[$this->claveDe($i, $agrupacion)][] = $i;
        }

        return $grupos;
    }

    private function metricas(array $internaciones, object $filtros, array $medias): array
    {
        $cantidades = array_fill_keys(self::INDICADORES, 0);
        $afiliados = [];
        $pacientes = [];
        $solicitados = 0;
        $autorizados = 0;
        $estadias = [];
        $esperados = 0;
        $demoras = [];

        foreach ($internaciones as $i) {
            foreach (self::INDICADORES as $indicador) {
                $cantidades[$indicador] += $this->cumple($i, $indicador, $filtros) ? 1 : 0;
            }
            if ($this->cumple($i, 'internados', $filtros)) {
                $pacientes[$i->dni] = true;
            }
            if (!$this->cumple($i, 'total', $filtros)) {
                continue;
            }
            $afiliados[$i->dni] = true;
            $solicitados += $i->dias_solicitados;
            $autorizados += $i->dias_autorizados ?? 0;
            if ($i->dias_demora !== null) {
                $demoras[] = $i->dias_demora;
            }
            if ($this->cumple($i, 'finalizadas', $filtros)) {
                $estadias[] = $i->dias;
                $esperados += $medias[$i->tipo] ?? 0;
            }
        }

        return $cantidades + [
            'afiliados' => count($afiliados),
            'pacientes_internados' => count($pacientes),
            'dias_solicitados' => $solicitados,
            'dias_autorizados' => $autorizados,
            'dias_efectivos' => array_sum($estadias),
            'permanencia_promedio' => $this->promedio($estadias),
            'permanencia_mediana' => $this->mediana($estadias),
            // La que tendría si cada tipo de internación durara lo que dura en el conjunto
            'permanencia_esperada' => $estadias && $medias ? round($esperados / count($estadias), 1) : null,
            'demora_registracion' => $this->promedio($demoras),
        ];
    }

    private function mediasPorTipo(array $internaciones, object $filtros): array
    {
        $estadias = [];
        foreach ($internaciones as $i) {
            if ($this->cumple($i, 'finalizadas', $filtros)) {
                $estadias[$i->tipo][] = $i->dias;
            }
        }

        return array_map(fn ($dias) => array_sum($dias) / count($dias), $estadias);
    }

    private function aperturas(array $internaciones, object $filtros): array
    {
        $delPeriodo = array_filter($internaciones, fn ($i) => $this->cumple($i, 'total', $filtros));
        $aperturas = [];
        foreach (self::APERTURAS as $apertura) {
            $filas = [];
            foreach ($this->separar($delPeriodo, $apertura) as $nombre => $propias) {
                $estadias = array_column(array_filter($propias, fn ($i) => $this->cumple($i, 'finalizadas', $filtros)), 'dias');
                $filas[] = [
                    'nombre' => (string) $nombre,
                    'cantidad' => count($propias),
                    'dias_efectivos' => array_sum($estadias),
                    'permanencia_promedio' => $this->promedio($estadias),
                    'permanencia_mediana' => $this->mediana($estadias),
                ];
            }
            usort($filas, fn ($a, $b) => [$b['cantidad'], $a['nombre']] <=> [$a['cantidad'], $b['nombre']]);
            $aperturas[$apertura] = $filas;
        }

        return $aperturas;
    }

    private function tiposVigentes(object $filtros): array
    {
        return DB::table('tb_tipo_internacion')
            ->where('vigente', 1)
            ->when($filtros->tipos_internacion, fn ($q) => $q->whereIn('cod_tipo_internacion', $filtros->tipos_internacion))
            ->pluck('descripcion')
            ->map(fn ($tipo) => trim($tipo))
            ->all();
    }

    private function conPoblacion(array $grupos, array $total, object $filtros): array
    {
        $tasa = fn (array $fila, int $afiliados) => $fila + [
            'afiliados_activos' => $afiliados,
            'tasa_mil' => $afiliados ? round($fila['total'] * 1000 / $afiliados, 2) : null,
        ];
        $activos = $this->afiliadosActivos($filtros)
            ->selectRaw("COALESCE(NULLIF(TRIM(s.nombre_sindicato), ''), ?) as filial, COUNT(DISTINCT x.dni) as cantidad", [self::SIN_FILIAL])
            ->groupBy('filial')
            ->pluck('cantidad', 'filial');
        foreach ($grupos as $nombre => $fila) {
            $grupos[$nombre] = $tasa($fila, (int) ($activos[$nombre] ?? 0));
        }

        return [$grupos, $tasa($total, $this->afiliadosActivos($filtros)->distinct()->count('x.dni'))];
    }

    /**
     * Afiliados activos al cierre del período, según sus fechas de alta y baja. La delegación es la actual: el
     * padrón no guarda la anterior. De los filtros, solo aplican los que son del afiliado.
     */
    private function afiliadosActivos(object $f)
    {
        $cierre = min($f->hasta, $this->hoy);

        return DB::table('tb_padron as x')
            ->leftJoin('tb_sindicatos as s', 's.cod_sindicato', '=', 'x.id_delegacion')
            ->where(fn ($q) => $q->whereNull('x.fe_alta')->orWhere('x.fe_alta', '<=', $cierre))
            // Los reactivados conservan la fecha de su baja anterior: en ellos manda el estado
            ->where(fn ($q) => $q->where('x.activo', 1)->orWhere('x.fe_baja', '>', $cierre))
            ->when($f->filiales, fn ($q) => $q->whereIn('x.id_delegacion', $f->filiales))
            ->when($f->tipos_beneficiario, fn ($q) => $q->whereIn('x.id_tipo_beneficiario', $f->tipos_beneficiario))
            ->when($f->edad_desde !== null, fn ($q) => $q->whereRaw('TIMESTAMPDIFF(YEAR, x.fe_nac, ?) >= ?', [$cierre, $f->edad_desde]))
            ->when($f->edad_hasta !== null, fn ($q) => $q->whereRaw('TIMESTAMPDIFF(YEAR, x.fe_nac, ?) <= ?', [$cierre, $f->edad_hasta]));
    }

    /**
     * Meses completos se comparan con la misma cantidad de meses anteriores; cualquier otro rango, con los días
     * inmediatamente anteriores. Null si en ese período todavía no se usaba el sistema.
     */
    private function periodoDeComparacion(object $filtros, string $comparar): ?array
    {
        $inicio = Carbon::parse($filtros->desde);
        $fin = Carbon::parse($filtros->hasta);
        $mesesCompletos = $inicio->day === 1 && $fin->isLastOfMonth();

        if ($comparar === 'anio') {
            $desde = $inicio->copy()->subYearNoOverflow();
            $hasta = $fin->copy()->subYearNoOverflow();
            $hasta = $mesesCompletos ? $hasta->endOfMonth() : $hasta;
        } else {
            $desde = $mesesCompletos
                ? $inicio->copy()->subMonths(($fin->year - $inicio->year) * 12 + $fin->month - $inicio->month + 1)
                : $inicio->copy()->subDays($inicio->diffInDays($fin) + 1);
            $hasta = $inicio->copy()->subDay();
        }

        return $desde->format('Y-m-d') < self::INICIO_DATOS
            ? null
            : ['desde' => $desde->format('Y-m-d'), 'hasta' => $hasta->format('Y-m-d')];
    }

    private function comparar(array $fila, array $anterior): array
    {
        return $fila + [
            'anterior' => $anterior,
            'total_anterior' => $anterior['total'],
            'variacion' => $anterior['total']
                ? round(($fila['total'] - $anterior['total']) * 100 / $anterior['total'], 1)
                : null,
        ];
    }

    private function tieneDatos(array $fila): bool
    {
        return $fila['total'] || $fila['internados'] || $fila['ingresos'] || $fila['egresos'] || ($fila['total_anterior'] ?? 0);
    }

    private function promedio(array $valores): ?float
    {
        return $valores ? round(array_sum($valores) / count($valores), 1) : null;
    }

    private function mediana(array $valores): ?float
    {
        if (!$valores) {
            return null;
        }
        sort($valores);
        $medio = intdiv(count($valores), 2);

        return count($valores) % 2 ? $valores[$medio] : ($valores[$medio - 1] + $valores[$medio]) / 2;
    }
}
