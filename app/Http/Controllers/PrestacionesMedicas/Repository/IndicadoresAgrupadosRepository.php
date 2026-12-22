<?php

namespace App\Http\Controllers\PrestacionesMedicas\Repository;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * R-00000756: informe económico y demanda prestacional, sobre los mismos trámites y filtros del tablero (copiado de OSPF).
 *
 * El coseguro es del trámite, no de cada práctica. Por práctica y por especialidad se reparte el total del
 * trámite en proporción a lo cargado en cada una, para que el informe sume lo mismo que el tablero.
 */
class IndicadoresAgrupadosRepository extends IndicadoresPrestacionalesRepository
{
    public const AGRUPACIONES = [
        'delegacion', 'tipo_tramite', 'practica', 'especialidad', 'beneficiario', 'afiliado', 'mes', 'semana', 'edad',
    ];
    private const POR_PRACTICA = ['practica', 'especialidad'];
    private const POR_PERIODO = ['mes', 'semana'];

    /** Edad máxima de cada rango. */
    private const EDADES = [
        '0 a 14 años' => 14, '15 a 29 años' => 29, '30 a 44 años' => 44, '45 a 59 años' => 59, '60 a 74 años' => 74,
        '75 años o más' => PHP_INT_MAX,
    ];

    /** Cantidad máxima de solicitudes por afiliado de cada tramo. */
    private const FRECUENCIAS = ['1' => 1, '2' => 2, '3' => 3, '4 a 5' => 5, '6 a 10' => 10, 'Más de 10' => PHP_INT_MAX];

    /** Primer día con solicitudes cargadas: antes no hay con qué comparar. */
    private $inicioDatos;

    /** Importes agrupados por un criterio, con la variación contra el período anterior. */
    public function getEconomico(object $filtros, string $agrupacion): array
    {
        $actual = $this->agrupar($filtros, [$agrupacion]);
        $comparacion = $this->periodoAnterior($filtros->desde, $filtros->hasta);
        $anterior = $comparacion
            ? $this->agrupar((object) array_merge((array) $filtros, $comparacion), [$agrupacion])
            : null;

        $filas = $this->cerrarGrupos($actual[$agrupacion], $agrupacion, $actual['total']);
        $importesAnteriores = array_map(fn ($a) => $a['importe_autorizado'], $anterior[$agrupacion] ?? []);
        if (in_array($agrupacion, self::POR_PERIODO, true)) {
            $desde = $comparacion['desde'] ?? $filtros->desde;
            $filas = $this->variacionEntrePeriodos($filas, $agrupacion, $importesAnteriores, $desde, $filtros->hasta);
        } else {
            foreach ($filas as &$fila) {
                $fila['variacion'] = $this->variacion($fila['importe_autorizado'], $importesAnteriores[$fila['clave']] ?? 0);
            }
            unset($fila);
        }

        $total = $this->cerrarGrupo($actual['total'], $actual['total']['importe_autorizado']);
        $total['variacion'] = $anterior
            ? $this->variacion($total['importe_autorizado'], $anterior['total']['importe_autorizado'])
            : null;

        return ['agrupacion' => $agrupacion, 'comparacion' => $comparacion, 'total' => $total, 'filas' => $filas];
    }

    /** Qué se pide, quién lo pide y cada cuánto. */
    public function getDemanda(object $filtros): array
    {
        $grupos = $this->agrupar($filtros, ['practica', 'especialidad', 'edad', 'beneficiario', 'mes', 'afiliado']);
        $cerrar = fn ($agrupacion) => $this->cerrarGrupos($grupos[$agrupacion], $agrupacion, $grupos['total']);

        $frecuencia = array_map(fn () => ['afiliados' => 0, 'solicitudes' => 0], self::FRECUENCIAS);
        foreach ($grupos['afiliado'] as $afiliado) {
            $tramo = $this->rango(self::FRECUENCIAS, $afiliado['solicitudes']);
            $frecuencia[$tramo]['afiliados']++;
            $frecuencia[$tramo]['solicitudes'] += $afiliado['solicitudes'];
        }

        return [
            'total' => $this->cerrarGrupo($grupos['total'], $grupos['total']['importe_autorizado']),
            'practicas' => $cerrar('practica'),
            'especialidades' => $cerrar('especialidad'),
            'edades' => $cerrar('edad'),
            'beneficiarios' => $cerrar('beneficiario'),
            'mensual' => $cerrar('mes'),
            'frecuencia' => array_map(
                fn ($tramo, $f) => ['tramo' => (string) $tramo] + $f,
                array_keys($frecuencia),
                $frecuencia
            ),
        ];
    }

    public function getTramites(object $filtros, string $indicador, array $corte, int $pagina, int $porPagina): array
    {
        $filtros->con_practicas = in_array($corte['agrupacion'] ?? null, self::POR_PRACTICA, true);

        return parent::getTramites($filtros, $indicador, $corte, $pagina, $porPagina);
    }

    protected function cumpleCorte(object $t, string $indicador, array $corte): bool
    {
        if (($corte['agrupacion'] ?? null) === null) {
            return parent::cumpleCorte($t, $indicador, $corte);
        }

        return array_key_exists($corte['clave'], $this->partes($t, $corte['agrupacion']));
    }

    /** Suma a cada trámite sus prácticas, recorridas en paralelo: las dos consultas vienen ordenadas por trámite. */
    protected function tramites(object $filtros): \Generator
    {
        if (empty($filtros->con_practicas)) {
            yield from parent::tramites($filtros);
            return;
        }

        $detalle = DB::table('tb_prestaciones_medicas_detalle as d')
            ->join('tb_prestaciones_medicas as p', 'p.cod_prestacion', '=', 'd.cod_prestacion')
            ->leftJoin('tb_practicas_matriz as m', 'm.id_identificador_practica', '=', 'd.id_identificador_practica')
            ->leftJoin('tb_practica_secciones as s', 's.id_seccion', '=', 'm.id_seccion')
            ->whereBetween('p.fecha_registra', [$filtros->desde, $filtros->hasta])
            ->orderBy('d.cod_prestacion')
            ->select(['d.cod_prestacion', 'd.id_identificador_practica', 'd.cantidad_solicitada'])
            ->selectRaw('d.precio_unitario * d.cantidad_solicitada as pedido')
            ->selectRaw('d.precio_unitario * COALESCE(NULLIF(d.cantidad_autorizada, 0), d.cantidad_solicitada) as concedido')
            ->selectRaw("d.estado_autoriza = 'NO' as rechazada")
            // La misma especialidad figura en más de un nomenclador: se suma por nombre
            ->selectRaw("COALESCE(NULLIF(UPPER(TRIM(s.descripcion)), ''), 'SIN IDENTIFICAR') as especialidad")
            ->cursor()
            ->getIterator();

        foreach (parent::tramites($filtros) as $tramite) {
            $tramite->practicas = [];
            while ($detalle->valid() && $detalle->current()->cod_prestacion <= $tramite->cod_prestacion) {
                if ((int) $detalle->current()->cod_prestacion === (int) $tramite->cod_prestacion) {
                    $tramite->practicas[] = $detalle->current();
                }
                $detalle->next();
            }
            yield $tramite;
        }
    }

    private function agrupar(object $filtros, array $agrupaciones): array
    {
        $filtros->con_practicas = (bool) array_intersect($agrupaciones, self::POR_PRACTICA);
        $grupos = ['total' => $this->acumuladorGrupo()] + array_fill_keys($agrupaciones, []);

        foreach ($this->tramites($filtros) as $t) {
            $this->sumarGrupo($grupos['total'], $t, $this->parteEntera());
            foreach ($agrupaciones as $agrupacion) {
                foreach ($this->partes($t, $agrupacion) as $clave => $parte) {
                    $grupos[$agrupacion][$clave] = $grupos[$agrupacion][$clave] ?? $this->acumuladorGrupo();
                    $this->sumarGrupo($grupos[$agrupacion][$clave], $t, $parte);
                }
            }
        }

        return $grupos;
    }

    /** Grupos a los que pertenece el trámite y qué parte de su coseguro le toca a cada uno. */
    private function partes(object $t, string $agrupacion): array
    {
        switch ($agrupacion) {
            case 'practica':
                return $this->repartir($t, 'id_identificador_practica', 0);
            case 'especialidad':
                return $this->repartir($t, 'especialidad', 'SIN IDENTIFICAR');
            case 'delegacion':
                $clave = $t->filial;
                break;
            case 'tipo_tramite':
                $clave = $t->tipo_tramite;
                break;
            case 'beneficiario':
                $clave = trim((string) $t->id_tipo_beneficiario) ?: 'SIN TIPO';
                break;
            case 'afiliado':
                $clave = $t->dni_afiliado;
                break;
            case 'edad':
                $clave = is_numeric($t->edad_afiliado) ? $this->rango(self::EDADES, (int) $t->edad_afiliado) : 'Sin edad';
                break;
            case 'mes':
                $clave = substr($t->fecha_registra, 0, 7) . '-01';
                break;
            default:
                $clave = Carbon::parse($t->fecha_registra)->startOfWeek()->format('Y-m-d');
        }

        return [$clave => $this->parteEntera()];
    }

    private function parteEntera(): array
    {
        return ['solicitado' => 1.0, 'autorizado' => 1.0, 'cantidad' => 0, 'autoriza' => true];
    }

    /** Reparte el trámite entre sus prácticas. Si ninguna tiene importe cargado, en partes iguales. */
    private function repartir(object $t, string $campo, $sinPracticas): array
    {
        if (!$t->practicas) {
            return [$sinPracticas => $this->parteEntera()];
        }
        $autorizadas = array_filter($t->practicas, fn ($p) => !(int) $p->rechazada) ?: $t->practicas;
        $pedido = array_sum(array_column($t->practicas, 'pedido'));
        $concedido = array_sum(array_column($autorizadas, 'concedido'));

        $partes = [];
        foreach ($t->practicas as $i => $p) {
            $clave = $p->$campo ?? $sinPracticas;
            $partes[$clave] = $partes[$clave] ?? ['solicitado' => 0.0, 'autorizado' => 0.0, 'cantidad' => 0, 'autoriza' => false];
            $partes[$clave]['solicitado'] += $pedido > 0 ? $p->pedido / $pedido : 1 / count($t->practicas);
            $partes[$clave]['cantidad'] += (int) $p->cantidad_solicitada;
            if (isset($autorizadas[$i])) {
                $partes[$clave]['autorizado'] += $concedido > 0 ? $p->concedido / $concedido : 1 / count($autorizadas);
                $partes[$clave]['autoriza'] = true;
            }
        }

        return $partes;
    }

    private function acumuladorGrupo(): array
    {
        return [
            'solicitudes' => 0, 'cantidad' => 0, 'autorizaciones' => 0, 'afiliados' => [], 'importe_solicitado' => 0.0,
            'importe_autorizado' => 0.0, 'importe_pendiente' => 0.0, 'solicitado_resuelto' => 0.0,
        ];
    }

    private function sumarGrupo(array &$a, object $t, array $parte): void
    {
        $solicitado = $t->solicitado * $parte['solicitado'];
        $a['solicitudes']++;
        $a['cantidad'] += $parte['cantidad'];
        $a['afiliados'][$t->dni_afiliado] = true;

        if ($t->estado !== self::ANULADA) {
            $a['importe_solicitado'] += $solicitado;
        }
        if ($this->cumple($t, 'resueltas')) {
            $a['solicitado_resuelto'] += $solicitado;
        }
        if ($this->cumple($t, 'pendientes')) {
            $a['importe_pendiente'] += $solicitado;
        }
        if (in_array($t->estado, [self::AUTORIZADA, self::PARCIAL], true)) {
            $a['importe_autorizado'] += $t->monto_pagar * $parte['autorizado'];
            $a['autorizaciones'] += $parte['autoriza'] ? 1 : 0;
        }
    }

    private function cerrarGrupo(array $a, float $autorizadoTotal): array
    {
        return [
            'solicitudes' => $a['solicitudes'],
            'cantidad' => $a['cantidad'],
            'afiliados' => count($a['afiliados']),
            'importe_solicitado' => round($a['importe_solicitado'], 2),
            'importe_autorizado' => round($a['importe_autorizado'], 2),
            'importe_pendiente' => round($a['importe_pendiente'], 2),
            'importe_diferencia' => $this->diferencia($a['solicitado_resuelto'], $a['importe_autorizado']),
            'importe_promedio' => $a['autorizaciones'] ? round($a['importe_autorizado'] / $a['autorizaciones'], 2) : null,
            'participacion' => $autorizadoTotal > 0 ? round($a['importe_autorizado'] * 100 / $autorizadoTotal, 1) : null,
        ];
    }

    /** Por período y por edad, en su orden natural; el resto, de mayor a menor coseguro autorizado. */
    private function cerrarGrupos(array $grupos, string $agrupacion, array $total): array
    {
        $nombres = $this->nombres($agrupacion, array_keys($grupos));
        $filas = [];
        foreach ($grupos as $clave => $a) {
            $filas[] = ['clave' => (string) $clave, 'nombre' => $nombres[$clave] ?? (string) $clave]
                + $this->cerrarGrupo($a, $total['importe_autorizado']);
        }
        if (in_array($agrupacion, self::POR_PERIODO, true)) {
            usort($filas, fn ($a, $b) => $a['clave'] <=> $b['clave']);
        } elseif ($agrupacion === 'edad') {
            $orden = array_flip(array_keys(self::EDADES));
            usort($filas, fn ($a, $b) => ($orden[$a['clave']] ?? PHP_INT_MAX) <=> ($orden[$b['clave']] ?? PHP_INT_MAX));
        } else {
            usort($filas, fn ($a, $b) => [$b['importe_autorizado'], $b['solicitudes']] <=> [$a['importe_autorizado'], $a['solicitudes']]);
        }

        return $filas;
    }

    /** Rótulo de las claves que no se muestran tal cual. */
    private function nombres(string $agrupacion, array $claves): array
    {
        switch ($agrupacion) {
            case 'practica':
                $nombres = [0 => 'SIN PRÁCTICA'];
                foreach (array_chunk($claves, 1000) as $lote) {
                    $practicas = DB::table('tb_practicas_matriz')
                        ->whereIn('id_identificador_practica', $lote)
                        ->get(['id_identificador_practica as id', 'codigo_practica as codigo', 'nombre_practica as nombre']);
                    foreach ($practicas as $p) {
                        $nombres[$p->id] = trim(preg_replace('/\s+/u', ' ', "$p->codigo - $p->nombre"));
                    }
                }

                // Prácticas que ya no están en la matriz
                return $nombres + array_map(fn ($clave) => "PRÁCTICA ELIMINADA ($clave)", array_combine($claves, $claves));
            case 'afiliado':
                $nombres = [];
                foreach (array_chunk($claves, 1000) as $lote) {
                    $afiliados = DB::table('tb_padron')
                        ->whereIn('dni', array_map('strval', $lote))
                        ->orderBy('activo')
                        ->orderBy('id')
                        ->get(['dni', 'apellidos', 'nombre']);
                    foreach ($afiliados as $a) {
                        $nombres[$a->dni] = trim(trim((string) $a->apellidos) . ' ' . trim((string) $a->nombre));
                    }
                }

                return $nombres;
            case 'beneficiario':
                $nombres = DB::table('tb_beneficiario')->pluck('tipo', 'id_tipo_beneficiario')
                    ->map(fn ($tipo) => mb_strtoupper(trim($tipo)))->all();

                return $nombres + ['SIN TIPO' => 'SIN TIPO DE BENEFICIARIO'];
            default:
                return [];
        }
    }

    /**
     * Meses completos se comparan con la misma cantidad de meses anteriores; cualquier otro rango, con los días
     * inmediatamente anteriores. Null si ese período no está completo en el sistema.
     */
    private function periodoAnterior(string $desde, string $hasta): ?array
    {
        $inicio = Carbon::parse($desde);
        $fin = Carbon::parse($hasta);
        if ($inicio->day === 1 && $fin->isLastOfMonth()) {
            $meses = ($fin->year - $inicio->year) * 12 + $fin->month - $inicio->month + 1;
            $anterior = $inicio->copy()->subMonths($meses);
        } else {
            $anterior = $inicio->copy()->subDays($inicio->diffInDays($fin) + 1);
        }

        return $anterior->format('Y-m-d') < $this->inicioDatos()
            ? null
            : ['desde' => $anterior->format('Y-m-d'), 'hasta' => $inicio->copy()->subDay()->format('Y-m-d')];
    }

    /** Cada mes o semana contra el inmediato anterior, solo si los dos están completos en lo consultado. */
    private function variacionEntrePeriodos(array $filas, string $agrupacion, array $anteriores, string $desde, string $hasta): array
    {
        $importes = $anteriores;
        foreach ($filas as $fila) {
            // Una semana puede empezar en el período anterior y terminar en este
            $importes[$fila['clave']] = ($importes[$fila['clave']] ?? 0) + $fila['importe_autorizado'];
        }
        $desde = max($desde, $this->inicioDatos());

        return array_map(function ($fila) use ($agrupacion, $importes, $desde, $hasta) {
            $inicio = Carbon::parse($fila['clave']);
            $previo = $agrupacion === 'mes' ? $inicio->copy()->subMonth() : $inicio->copy()->subWeek();
            $fin = $agrupacion === 'mes' ? $inicio->copy()->endOfMonth() : $inicio->copy()->addDays(6);
            $completo = $previo->format('Y-m-d') >= $desde && $fin->format('Y-m-d') <= $hasta;

            return $fila + ['variacion' => $completo
                ? $this->variacion($importes[$fila['clave']], $importes[$previo->format('Y-m-d')] ?? 0)
                : null];
        }, $filas);
    }

    /** Cada base empezó a cargar solicitudes en una fecha distinta: se toma de los datos. */
    private function inicioDatos(): string
    {
        if ($this->inicioDatos === null) {
            $primera = DB::table('tb_prestaciones_medicas')->min('fecha_registra');
            $this->inicioDatos = $primera ? substr($primera, 0, 10) : '9999-12-31';
        }

        return $this->inicioDatos;
    }

    private function variacion(float $actual, float $anterior): ?float
    {
        return $anterior > 0 ? round(($actual - $anterior) * 100 / $anterior, 1) : null;
    }

    /** Primer rango cuyo máximo alcanza al valor. */
    private function rango(array $rangos, int $valor): string
    {
        foreach ($rangos as $rango => $maximo) {
            if ($valor <= $maximo) {
                return (string) $rango;
            }
        }

        return (string) array_key_last($rangos);
    }
}
