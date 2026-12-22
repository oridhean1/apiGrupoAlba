<?php

namespace App\Http\Controllers\PrestacionesMedicas\Repository;

use Illuminate\Support\Facades\DB;

/**
 * R-00000756: Indicadores Prestacionales (tablero y delegaciones), copiado de OSPF. Mismo código para Alba y OSV.
 *
 * Todos los informes y el detalle salen del mismo recorrido (tramites()) y de la misma condición
 * (cumple()), para que el detalle de un indicador tenga siempre la cantidad que muestra el indicador.
 *
 * Diferencias con OSPF: Alba y OSV no guardan el historial de estados de los trámites, así que no hay
 * tiempos, devoluciones, reciclados ni autorizaciones automáticas.
 * - Importes: coseguro. Solicitado: precio por cantidad pedida de cada práctica. Autorizado: el total del
 *   trámite, que el auditor recalcula al resolver.
 * - Delegación: la elegida al cargar el trámite.
 * - Anuladas: las eliminadas, con el estado ELIMINADO o borradas.
 */
class IndicadoresPrestacionalesRepository
{
    protected const AUTORIZADA = 1;
    protected const PENDIENTE = 2;
    private const NO_AUTORIZADA = 3;
    protected const PARCIAL = 6;
    protected const ANULADA = 7;

    private const RESUELTOS = [self::AUTORIZADA, self::NO_AUTORIZADA, self::PARCIAL];
    private const SIN_DELEGACION = 'SIN DELEGACIÓN';

    public const INDICADORES = ['ingresadas', 'autorizadas', 'parciales', 'rechazadas', 'resueltas', 'pendientes', 'anuladas'];

    /** Tablero y delegaciones del período, en un solo recorrido. */
    public function getInforme(object $filtros): array
    {
        $total = $this->acumulador();
        $delegaciones = [];
        $dias = [];
        $tipos = [];
        $prioridades = [];

        foreach ($this->tramites($filtros) as $t) {
            $this->sumar($total, $t);

            $delegaciones[$t->filial] = $delegaciones[$t->filial] ?? $this->acumulador();
            $this->sumar($delegaciones[$t->filial], $t);

            $dia = substr($t->fecha_registra, 0, 10);
            $dias[$dia] = $dias[$dia] ?? ['fecha' => $dia, 'ingresadas' => 0, 'autorizadas' => 0];
            $dias[$dia]['ingresadas']++;
            $dias[$dia]['autorizadas'] += in_array($t->estado, [self::AUTORIZADA, self::PARCIAL], true) ? 1 : 0;

            $tipos[$t->tipo_tramite] = ($tipos[$t->tipo_tramite] ?? 0) + 1;
            $prioridades[$t->prioridad] = ($prioridades[$t->prioridad] ?? 0) + 1;
        }

        ksort($dias);
        arsort($tipos);
        arsort($prioridades);

        return [
            'tablero' => $this->cerrar($total),
            'evolucion' => array_values($dias),
            'tipos_tramite' => $this->pares($tipos),
            'prioridades' => $this->pares($prioridades),
            'delegaciones' => $this->cerrarDelegaciones($delegaciones),
        ];
    }

    /**
     * Trámites que componen un indicador, del más nuevo al más viejo.
     *
     * @param array $corte delegación de la fila sobre la que se hizo clic
     */
    public function getTramites(object $filtros, string $indicador, array $corte, int $pagina, int $porPagina): array
    {
        $coinciden = [];
        foreach ($this->tramites($filtros) as $t) {
            if ($this->cumpleCorte($t, $indicador, $corte) && $this->cumple($t, $indicador)) {
                $coinciden[] = $t;
            }
        }
        $total = count($coinciden);
        $filas = array_slice(array_reverse($coinciden), ($pagina - 1) * $porPagina, $porPagina);

        return ['total' => $total, 'filas' => $this->conDatosDeDetalle($filas)];
    }

    /** Opciones de los filtros de selección múltiple. */
    public function getCatalogos(): array
    {
        return [
            'filiales' => DB::table('tb_sindicatos')
                ->whereIn('cod_sindicato', DB::table('tb_prestacion_medicas_detalle_tramite')->whereNotNull('cod_sindicato')->distinct()->select('cod_sindicato'))
                ->orderBy('nombre_sindicato')
                ->get(['cod_sindicato as id', 'nombre_sindicato as nombre']),
            'estados' => DB::table('tb_tipo_estado_prestacion')
                ->whereIn('cod_tipo_estado', [self::AUTORIZADA, self::PENDIENTE, self::NO_AUTORIZADA, self::PARCIAL, self::ANULADA])
                ->orderBy('cod_tipo_estado')
                ->get(['cod_tipo_estado as id', 'descripcion as nombre']),
            'tipos_tramite' => DB::table('tb_prestacion_medica_tipo_tramite')
                ->orderBy('descripcion')
                ->get(['id_tipo_tramite as id', 'descripcion as nombre']),
            'prioridades' => DB::table('tb_prestacion_medica_tipo_prioridad')
                ->get(['id_tipo_prioridad as id', 'descripcion as nombre']),
            'usuarios' => DB::table('tb_usuarios')
                ->whereIn('cod_usuario', DB::table('tb_prestaciones_medicas')->distinct()->select('usuario_registra'))
                ->orderBy('nombre_apellidos')
                ->get(['cod_usuario as id', 'nombre_apellidos as nombre']),
            'tipos_beneficiario' => DB::table('tb_beneficiario')
                ->orderBy('tipo')
                ->get(['id_tipo_beneficiario as id', 'tipo as nombre']),
            'especialidades' => DB::table('tb_practica_secciones as s')
                ->join('tb_practica_nomenclador as n', 'n.id_nomenclador', '=', 's.id_nomenclador')
                ->where('s.vigente', 1)
                ->orderBy('s.descripcion')
                ->get(['s.id_seccion as id', 's.descripcion as nombre', 'n.descripcion as nomenclador']),
        ];
    }

    /** Trámites filtrados, en orden de carga. */
    protected function tramites(object $filtros): \Generator
    {
        $periodo = [$filtros->desde, $filtros->hasta];

        $filas = $this->consultaBase($filtros, $periodo)
            ->leftJoin('tb_prestacion_medica_tipo_tramite as tt', 'tt.id_tipo_tramite', '=', 't.id_tipo_tramite')
            ->leftJoin('tb_prestacion_medica_tipo_prioridad as tp', 'tp.id_tipo_prioridad', '=', 't.id_tipo_prioridad')
            ->leftJoin('tb_sindicatos as s', 's.cod_sindicato', '=', 't.cod_sindicato')
            ->orderBy('p.cod_prestacion')
            ->select([
                'p.cod_prestacion', 'p.numero_tramite', 'p.fecha_registra', 'p.dni_afiliado', 'p.monto_pagar',
                'p.edad_afiliado', 'x.id_tipo_beneficiario', 't.id_tipo_prioridad', 'pe.pedido',
            ])
            ->selectRaw('IF(p.deleted_at IS NULL, p.cod_tipo_estado, ?) as estado', [self::ANULADA])
            ->selectRaw("COALESCE(tt.descripcion, 'SIN TIPO') as tipo_tramite")
            ->selectRaw("COALESCE(tp.descripcion, 'SIN PRIORIDAD') as prioridad")
            ->selectRaw('COALESCE(NULLIF(TRIM(s.nombre_sindicato), \'\'), ?) as filial', [self::SIN_DELEGACION])
            ->cursor();

        foreach ($filas as $fila) {
            yield $this->completar($fila);
        }
    }

    /** @param array|null $periodo fechas de carga; null trae los trámites de cualquier fecha */
    protected function consultaBase(object $f, ?array $periodo)
    {
        // Hay DNI repetidos en el padrón: se toma el registro activo y, entre iguales, el último
        $padron = DB::table('tb_padron')
            ->selectRaw("TRIM(LEADING '0' FROM dni) as dni, id_tipo_beneficiario")
            ->selectRaw("ROW_NUMBER() OVER (PARTITION BY TRIM(LEADING '0' FROM dni) ORDER BY activo DESC, id DESC) as orden");

        // Lo solicitado no cambia al auditar: el auditor cambia la cantidad autorizada, no el precio ni lo pedido
        $pedido = DB::table('tb_prestaciones_medicas_detalle')
            ->selectRaw('cod_prestacion, SUM(precio_unitario * cantidad_solicitada) as pedido')
            ->groupBy('cod_prestacion');

        return DB::table('tb_prestaciones_medicas as p')
            ->join('tb_prestacion_medicas_detalle_tramite as t', 't.id_detalle_tramite', '=', 'p.id_detalle_tramite')
            ->leftJoinSub($padron, 'x', function ($join) {
                $join->on('x.dni', '=', DB::raw("TRIM(LEADING '0' FROM p.dni_afiliado)"))->where('x.orden', 1);
            })
            ->leftJoinSub($pedido, 'pe', 'pe.cod_prestacion', '=', 'p.cod_prestacion')
            ->when($periodo, fn ($q) => $q->whereBetween('p.fecha_registra', $periodo))
            ->when($f->filiales, fn ($q) => $q->whereIn('t.cod_sindicato', $f->filiales))
            ->when($f->tipos_tramite, fn ($q) => $q->whereIn('t.id_tipo_tramite', $f->tipos_tramite))
            ->when($f->prioridades, fn ($q) => $q->whereIn('t.id_tipo_prioridad', $f->prioridades))
            ->when($f->usuarios, fn ($q) => $q->whereIn('p.usuario_registra', $f->usuarios))
            ->when($f->tipos_beneficiario, fn ($q) => $q->whereIn('x.id_tipo_beneficiario', $f->tipos_beneficiario))
            ->when($f->estados, fn ($q) => $q->whereIn(DB::raw('IF(p.deleted_at IS NULL, p.cod_tipo_estado, ' . self::ANULADA . ')'), $f->estados))
            ->when($f->edad_desde !== null, fn ($q) => $q->whereRaw('CAST(p.edad_afiliado AS UNSIGNED) >= ?', [$f->edad_desde]))
            ->when($f->edad_hasta !== null, fn ($q) => $q->whereRaw('CAST(p.edad_afiliado AS UNSIGNED) <= ?', [$f->edad_hasta]))
            ->when($f->importe_desde !== null, fn ($q) => $q->where('p.monto_pagar', '>=', $f->importe_desde))
            ->when($f->importe_hasta !== null, fn ($q) => $q->where('p.monto_pagar', '<=', $f->importe_hasta))
            ->when($f->practica, fn ($q) => $q->whereExists(fn ($d) => $d->selectRaw('1')
                ->from('tb_prestaciones_medicas_detalle as d')
                ->whereColumn('d.cod_prestacion', 'p.cod_prestacion')
                ->where('d.id_identificador_practica', $f->practica)))
            ->when($f->especialidades, fn ($q) => $q->whereExists(fn ($d) => $d->selectRaw('1')
                ->from('tb_prestaciones_medicas_detalle as d')
                ->join('tb_practicas_matriz as m', 'm.id_identificador_practica', '=', 'd.id_identificador_practica')
                ->whereColumn('d.cod_prestacion', 'p.cod_prestacion')
                ->whereIn('m.id_seccion', $f->especialidades)));
    }

    private function completar(object $fila): object
    {
        $fila->estado = (int) $fila->estado;
        $fila->monto_pagar = (float) $fila->monto_pagar;
        // Trámites sin prácticas cargadas: lo único que hay es el total
        $fila->solicitado = $fila->pedido !== null ? (float) $fila->pedido : $fila->monto_pagar;

        return $fila;
    }

    protected function cumple(object $t, string $indicador): bool
    {
        switch ($indicador) {
            case 'ingresadas':
                return true;
            case 'autorizadas':
                return $t->estado === self::AUTORIZADA;
            case 'parciales':
                return $t->estado === self::PARCIAL;
            case 'rechazadas':
                return $t->estado === self::NO_AUTORIZADA;
            case 'resueltas':
                return in_array($t->estado, self::RESUELTOS, true);
            case 'pendientes':
                return $t->estado === self::PENDIENTE;
            case 'anuladas':
                return $t->estado === self::ANULADA;
            default:
                return false;
        }
    }

    protected function cumpleCorte(object $t, string $indicador, array $corte): bool
    {
        return $corte['filial'] === null || $t->filial === $corte['filial'];
    }

    private function acumulador(): array
    {
        return array_fill_keys(self::INDICADORES, 0) + [
            'afiliados' => [], 'importe_solicitado' => 0.0, 'importe_autorizado' => 0.0,
            'importe_pendiente' => 0.0, 'solicitado_resuelto' => 0.0,
        ];
    }

    private function sumar(array &$a, object $t): void
    {
        foreach (self::INDICADORES as $indicador) {
            $a[$indicador] += $this->cumple($t, $indicador) ? 1 : 0;
        }
        $a['afiliados'][$t->dni_afiliado] = true;

        if ($t->estado !== self::ANULADA) {
            $a['importe_solicitado'] += $t->solicitado;
        }
        if ($this->cumple($t, 'resueltas')) {
            $a['solicitado_resuelto'] += $t->solicitado;
        }
        if (in_array($t->estado, [self::AUTORIZADA, self::PARCIAL], true)) {
            $a['importe_autorizado'] += $t->monto_pagar;
        }
        if ($this->cumple($t, 'pendientes')) {
            $a['importe_pendiente'] += $t->solicitado;
        }
    }

    private function cerrar(array $a): array
    {
        $autorizadas = $a['autorizadas'] + $a['parciales'];
        $vigentes = $a['ingresadas'] - $a['anuladas'];

        $fila = array_intersect_key($a, array_flip(self::INDICADORES));
        $fila['afiliados'] = count($a['afiliados']);
        $fila['importe_solicitado'] = round($a['importe_solicitado'], 2);
        $fila['importe_autorizado'] = round($a['importe_autorizado'], 2);
        $fila['importe_pendiente'] = round($a['importe_pendiente'], 2);
        $fila['importe_diferencia'] = $this->diferencia($a['solicitado_resuelto'], $a['importe_autorizado']);
        $fila['importe_promedio'] = $autorizadas ? round($a['importe_autorizado'] / $autorizadas, 2) : null;
        $fila['porcentaje_resueltas'] = $vigentes ? round($a['resueltas'] * 100 / $vigentes, 1) : null;

        return $fila;
    }

    /**
     * Solicitado menos autorizado. El precio unitario se guarda redondeado a centavos, así que precio por cantidad
     * puede no dar justo el total: las diferencias de menos de un peso son ese redondeo, no un recorte del auditor.
     */
    protected function diferencia(float $solicitado, float $autorizado): float
    {
        $diferencia = round($solicitado - $autorizado, 2);

        return abs($diferencia) < 1 ? 0.0 : $diferencia;
    }

    private function cerrarDelegaciones(array $delegaciones): array
    {
        $filas = [];
        foreach ($delegaciones as $filial => $a) {
            $filas[] = ['delegacion' => (string) $filial] + $this->cerrar($a);
        }
        usort($filas, fn ($a, $b) => $b['ingresadas'] <=> $a['ingresadas']);

        return $filas;
    }

    /** Nombre del afiliado, de quien cargó y motivos, solo para las filas de la página. */
    private function conDatosDeDetalle(array $filas): array
    {
        $codigos = array_map(fn ($t) => $t->cod_prestacion, $filas);
        $tramites = DB::table('tb_prestaciones_medicas as p')
            ->leftJoin('tb_usuarios as u', 'u.cod_usuario', '=', 'p.usuario_registra')
            ->leftJoin('tb_tipo_estado_prestacion as e', 'e.cod_tipo_estado', '=', 'p.cod_tipo_estado')
            ->whereIn('p.cod_prestacion', $codigos)
            ->get(['p.cod_prestacion', 'u.nombre_apellidos as usuario', 'e.descripcion as estado'])
            ->keyBy('cod_prestacion');
        // Quién auditó: el último usuario que resolvió una práctica del trámite
        $auditores = DB::table('tb_prestaciones_medicas_autorizadas as a')
            ->join('tb_prestaciones_medicas_detalle as d', 'd.cod_detalle', '=', 'a.cod_detalle')
            ->leftJoin('tb_usuarios as u', 'u.cod_usuario', '=', 'a.cod_usuario_audita')
            ->whereIn('d.cod_prestacion', $codigos)
            ->orderBy('a.fecha_autorizacion')
            ->get(['d.cod_prestacion', 'u.nombre_apellidos as auditor'])
            ->pluck('auditor', 'cod_prestacion');
        $afiliados = DB::table('tb_padron')
            ->whereIn('dni', array_map(fn ($t) => $t->dni_afiliado, $filas))
            ->orderBy('activo')
            ->orderBy('id')
            ->get(['dni', 'apellidos', 'nombre'])
            ->keyBy('dni');
        $rechazos = DB::table('tb_prestaciones_medicas_autorizadas as a')
            ->join('tb_prestaciones_medicas_detalle as d', 'd.cod_detalle', '=', 'a.cod_detalle')
            ->leftJoin('tb_tipo_rechazo_prestacion as r', 'r.cod_tipo_rechazo', '=', 'a.cod_tipo_rechazo')
            ->whereIn('d.cod_prestacion', $codigos)
            ->where('a.estado_autoriza', 'NO')
            ->get(['d.cod_prestacion', 'r.descripcion_corta as motivo', 'a.observaciones', 'a.observacion_auditoria_medica'])
            ->groupBy('cod_prestacion');

        return array_map(function ($t) use ($tramites, $auditores, $afiliados, $rechazos) {
            $datos = $tramites[$t->cod_prestacion] ?? null;
            $afiliado = $afiliados[$t->dni_afiliado] ?? null;
            $motivos = collect($rechazos[$t->cod_prestacion] ?? [])
                ->map(fn ($r) => implode(' - ', array_unique(array_filter(array_map(
                    fn ($texto) => trim((string) $texto),
                    [$r->motivo, $r->observaciones, $r->observacion_auditoria_medica]
                )))))
                ->filter()->unique()->implode(' / ');
            $auditor = in_array($t->estado, self::RESUELTOS, true) ? trim((string) ($auditores[$t->cod_prestacion] ?? '')) : '';

            return [
                'cod_prestacion' => (int) $t->cod_prestacion,
                'numero_tramite' => $t->numero_tramite,
                'fecha' => $t->fecha_registra,
                'dni' => $t->dni_afiliado,
                'afiliado' => $afiliado ? trim(trim((string) $afiliado->apellidos) . ' ' . trim((string) $afiliado->nombre)) : null,
                'delegacion' => $t->filial,
                'tipo_tramite' => $t->tipo_tramite,
                'prioridad' => $t->prioridad,
                'estado' => $t->estado === self::ANULADA ? 'ANULADA' : ($datos->estado ?? null),
                'usuario' => $datos->usuario ?? null,
                'auditor' => $auditor ?: null,
                'importe_solicitado' => $t->solicitado,
                'importe_autorizado' => in_array($t->estado, [self::AUTORIZADA, self::PARCIAL], true) ? $t->monto_pagar : null,
                'motivo_rechazo' => $motivos ?: null,
            ];
        }, $filas);
    }

    private function pares(array $cantidades): array
    {
        return array_map(
            fn ($nombre, $cantidad) => ['nombre' => (string) $nombre, 'cantidad' => $cantidad],
            array_keys($cantidades),
            $cantidades
        );
    }
}
