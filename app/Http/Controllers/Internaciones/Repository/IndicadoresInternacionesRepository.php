<?php

namespace App\Http\Controllers\Internaciones\Repository;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * R-00000757: Indicadores de Internaciones (tablero y censo hospitalario), copiado de OSPF (R-00000741). Los
 * informes agrupados están en InformesInternacionesRepository.
 *
 * Diferencias con OSPF (dbalba y dbosv tienen el mismo esquema):
 * - Los códigos de estado son otros: pendiente es el 2 y no existe "pendiente de documentación".
 * - La internación cerrada se marca en tb_internaciones.cerrar ('SI'), no en cerrar_internacion (1).
 * - No hay tb_internaciones_log: sin fecha de carga y de resolución no se calculan las horas de auditoría.
 * - tb_internaciones no tiene plan_afiliado ni fecha_actualiza: no hay filtro por plan.
 *
 * El tablero, el censo y el detalle salen del mismo recorrido (internaciones()) y de la misma condición
 * (cumple()), para que el detalle de un indicador tenga siempre los registros que cuenta el indicador.
 *
 * Criterios confirmados por el cliente:
 * - Sin fecha de egreso: "Internado" hasta cumplir los días autorizados y después "Sin confirmar". Las que
 *   todavía no se auditaron no tienen días autorizados: se usan los solicitados.
 * - Prolongada: más de 15 días, modificable desde la pantalla.
 * - Prórroga: la que tiene tipo de egreso PRORROGA. No suma como ingreso, egreso ni reinternación.
 * - Reinternación: nuevo ingreso dentro de los 30 días del egreso anterior del mismo afiliado.
 * - Días sin cobertura: los de permanencia que superan los autorizados, sumando los de sus prórrogas.
 *
 * Las anuladas no se cuentan en ningún indicador. Las rechazadas se cuentan como trámite, pero no en los
 * datos hospitalarios (internados, ingresos, egresos, permanencia y reinternaciones).
 */
class IndicadoresInternacionesRepository
{
    private const AUTORIZADA = 1;
    private const PENDIENTE = 2;
    private const NO_AUTORIZADA = 3;
    private const PARCIAL = 6;
    private const ANULADA = 7;

    public const INTERNADO = 'internado';
    public const EGRESADO = 'egresado';
    public const SIN_CONFIRMAR = 'sin_confirmar';
    public const ESTADOS_HOSPITALARIOS = [self::INTERNADO, self::EGRESADO, self::SIN_CONFIRMAR];

    /** Fecha con la que se decide si una internación entra en el período. */
    public const CRITERIOS = ['ingreso', 'egreso', 'carga', 'resolucion'];

    /** Indicadores del tablero que se calculan sobre las internaciones del período. */
    private const DEL_PERIODO = [
        'total', 'autorizadas', 'parciales', 'rechazadas', 'pendientes', 'documentacion', 'finalizadas',
        'prolongadas', 'reinternaciones', 'prorrogas', 'prorrogas_autorizadas', 'auditadas',
        'cobertura_vencida', 'sin_cobertura',
    ];
    public const INDICADORES = [...self::DEL_PERIODO, 'internados', 'sin_confirmar', 'ingresos', 'egresos'];
    public const INDICADORES_CENSO = ['censo', 'internados', 'sin_confirmar', 'ingresos', 'egresos'];
    public const AGRUPACIONES = ['tipo', 'diagnostico', 'delegacion', 'institucion', 'edad', 'estado', 'hospitalario'];

    private const DIAS_REINTERNACION = 30;
    /** Una demora de registración mayor es un año de ingreso mal cargado: no se promedia. */
    private const DEMORA_MAXIMA = 180;
    private const TIPO_EGRESO_PRORROGA = 'PRORROGA';
    protected const SIN_DATO = 'SIN IDENTIFICAR';
    protected const SIN_FILIAL = 'SIN FILIAL';
    private const ZONA_HORARIA = 'America/Argentina/Buenos_Aires';
    /** Hay fechas cargadas con el año mal escrito (0001, 0025): no sirven para calcular. */
    private const FECHA_MINIMA = '2000-01-01';

    /** Edad máxima de cada rango, los mismos de los Indicadores Prestacionales. */
    private const EDADES = [
        '0 a 14 años' => 14, '15 a 29 años' => 29, '30 a 44 años' => 44, '45 a 59 años' => 59, '60 a 74 años' => 74,
        '75 años o más' => PHP_INT_MAX,
    ];

    protected $hoy;

    public function __construct()
    {
        $this->hoy = Carbon::now(self::ZONA_HORARIA)->format('Y-m-d');
    }

    public function getTablero(object $filtros): array
    {
        $cantidades = array_fill_keys(self::INDICADORES, 0);
        $afiliados = [];
        $pacientes = [];
        $dias = ['solicitados' => 0, 'autorizados' => 0, 'efectivos' => 0];
        $horas = [];
        $evolucion = [];
        $grupos = array_fill_keys(self::AGRUPACIONES, []);

        foreach ($this->internaciones($filtros, $this->hoy) as $i) {
            foreach (self::INDICADORES as $indicador) {
                $cantidades[$indicador] += $this->cumple($i, $indicador, $filtros) ? 1 : 0;
            }
            if ($this->cumple($i, 'internados', $filtros)) {
                $pacientes[$i->dni] = true;
            }
            if ($this->cumple($i, 'ingresos', $filtros)) {
                $this->sumarDia($evolucion, $i->ingreso, 'ingresos', 1);
            }
            if ($this->cumple($i, 'egresos', $filtros)) {
                $this->sumarDia($evolucion, $i->egreso, 'egresos', 1);
            }
            if (!$this->cumple($i, 'total', $filtros)) {
                continue;
            }

            $afiliados[$i->dni] = true;
            $dias['solicitados'] += $i->dias_solicitados;
            $dias['autorizados'] += $i->dias_autorizados ?? 0;
            if ($this->cumple($i, 'finalizadas', $filtros)) {
                $dias['efectivos'] += $i->dias;
            }
            if ($i->horas_auditoria !== null) {
                $horas[] = $i->horas_auditoria;
            }

            $fecha = $this->fechaDe($i, $filtros->criterio);
            $this->sumarDia($evolucion, $fecha, 'internaciones', 1);
            $this->sumarDia($evolucion, $fecha, 'dias_solicitados', $i->dias_solicitados);
            $this->sumarDia($evolucion, $fecha, 'dias_autorizados', $i->dias_autorizados ?? 0);

            foreach (self::AGRUPACIONES as $agrupacion) {
                $clave = $this->claveDe($i, $agrupacion);
                $grupos[$agrupacion][$clave] = ($grupos[$agrupacion][$clave] ?? 0) + 1;
            }
        }
        ksort($evolucion);

        return [
            'tablero' => $cantidades + [
                'afiliados' => count($afiliados),
                'pacientes_internados' => count($pacientes),
                'dias_solicitados' => $dias['solicitados'],
                'dias_autorizados' => $dias['autorizados'],
                'dias_efectivos' => $dias['efectivos'],
                'permanencia_promedio' => $cantidades['finalizadas']
                    ? round($dias['efectivos'] / $cantidades['finalizadas'], 1)
                    : null,
                'horas_auditoria' => $horas ? round(array_sum($horas) / count($horas), 1) : null,
            ],
            'evolucion' => array_values($evolucion),
            'grupos' => [
                'edad' => $this->pares(array_replace(
                    array_intersect_key(array_fill_keys(array_keys(self::EDADES), 0), $grupos['edad']),
                    $grupos['edad']
                )),
            ] + array_map(function ($grupo) {
                arsort($grupo);
                return $this->pares($grupo);
            }, $grupos),
        ];
    }

    /** Situación hospitalaria a una fecha. El estado de autorización es el actual. */
    public function getCenso(object $filtros, string $fecha): array
    {
        $cantidades = array_fill_keys(self::INDICADORES_CENSO, 0);
        $pacientes = [];
        $dias = 0;
        $grupos = ['institucion' => [], 'delegacion' => [], 'tipo' => []];
        $filas = [];

        foreach ($this->internaciones($filtros, $fecha) as $i) {
            foreach (self::INDICADORES_CENSO as $indicador) {
                $cantidades[$indicador] += $this->cumpleCenso($i, $indicador, $fecha) ? 1 : 0;
            }
            if ($this->cumpleCenso($i, 'censo', $fecha)) {
                $filas[] = $i;
            }
            if (!$this->cumpleCenso($i, 'internados', $fecha)) {
                continue;
            }
            $pacientes[$i->dni] = true;
            $dias += $i->dias;
            foreach (array_keys($grupos) as $agrupacion) {
                $clave = $this->claveDe($i, $agrupacion);
                $grupos[$agrupacion][$clave] = $grupos[$agrupacion][$clave] ?? ['cantidad' => 0, 'dias' => 0];
                $grupos[$agrupacion][$clave]['cantidad']++;
                $grupos[$agrupacion][$clave]['dias'] += $i->dias;
            }
        }
        // Primero los internados, después los egresos del día y al final lo que falta confirmar
        $orden = array_flip([self::INTERNADO, self::EGRESADO, self::SIN_CONFIRMAR]);
        usort($filas, fn ($a, $b) => $orden[$a->situacion] <=> $orden[$b->situacion]);

        return [
            'fecha' => $fecha,
            'datos_desde' => DB::table('tb_internaciones')->min('fecha_internacion'),
            'resumen' => $cantidades + [
                'pacientes_internados' => count($pacientes),
                'permanencia_promedio' => $cantidades['internados'] ? round($dias / $cantidades['internados'], 1) : null,
            ],
            'grupos' => array_map(function ($grupo) {
                uasort($grupo, fn ($a, $b) => $b['cantidad'] <=> $a['cantidad']);

                return array_map(fn ($nombre, $g) => [
                    'nombre' => (string) $nombre,
                    'cantidad' => $g['cantidad'],
                    'permanencia_promedio' => round($g['dias'] / $g['cantidad'], 1),
                ], array_keys($grupo), $grupo);
            }, $grupos),
            'filas' => $this->paraGrilla($filas),
        ];
    }

    /** Internaciones que componen un indicador del tablero, o un grupo de uno de sus gráficos. */
    public function getDetalle(object $filtros, string $indicador, ?string $agrupacion, ?string $clave): array
    {
        $filas = [];
        foreach ($this->internaciones($filtros, $this->hoy) as $i) {
            if ($this->cumple($i, $indicador, $filtros) && ($agrupacion === null || $this->claveDe($i, $agrupacion) === $clave)) {
                $filas[] = $i;
            }
        }

        return $this->paraGrilla($filas);
    }

    /** Opciones de los filtros. Instituciones y diagnósticos: solo los que tienen internaciones. */
    public function getCatalogos(): array
    {
        $usados = fn (string $columna) => DB::table('tb_internaciones')->whereNotNull($columna)->distinct()->select($columna);

        return [
            'filiales' => DB::table('tb_sindicatos')
                ->whereIn('cod_sindicato', DB::table('tb_padron')->whereNotNull('id_delegacion')->distinct()->select('id_delegacion'))
                ->orderBy('nombre_sindicato')
                ->get(['cod_sindicato as id', 'nombre_sindicato as nombre']),
            'prestadores' => DB::table('tb_prestador')
                ->whereIn('cod_prestador', $usados('cod_prestador'))
                ->orderBy('razon_social')
                ->get(['cod_prestador as id', 'razon_social as nombre']),
            'auditores' => DB::table('tb_usuarios')
                ->whereIn('cod_usuario', DB::table('tb_internaciones_auditadas')->whereNotNull('cod_usuario')->distinct()->select('cod_usuario'))
                ->orderBy('nombre_apellidos')
                ->get(['cod_usuario as id', 'nombre_apellidos as nombre']),
            'usuarios' => DB::table('tb_usuarios')
                ->whereIn('cod_usuario', $usados('cod_usuario_registra'))
                ->orderBy('nombre_apellidos')
                ->get(['cod_usuario as id', 'nombre_apellidos as nombre']),
            'tipos_internacion' => DB::table('tb_tipo_internacion')
                ->where('vigente', 1)
                ->orWhereIn('cod_tipo_internacion', $usados('cod_tipo_internacion'))
                ->orderBy('descripcion')
                ->get(['cod_tipo_internacion as id', 'descripcion as nombre']),
            'estados' => DB::table('tb_tipo_estado_prestacion')
                ->whereIn('cod_tipo_estado', [self::AUTORIZADA, self::PARCIAL, self::NO_AUTORIZADA, self::PENDIENTE])
                ->orderBy('cod_tipo_estado')
                ->get(['cod_tipo_estado as id', 'descripcion as nombre']),
            'diagnosticos' => DB::table('tb_tipo_diagnostico_internacion')
                ->whereIn('cod_tipo_diagnostico', $usados('cod_tipo_diagnostico'))
                ->orderBy('descripcion')
                ->get(['cod_tipo_diagnostico as id', 'descripcion as nombre']),
            'tipos_egreso' => DB::table('tb_tipo_egreso_internacion')
                ->orderBy('descripcion')
                ->get(['cod_tipo_egreso as id', 'descripcion as nombre']),
            // tb_internaciones no guarda el plan del afiliado
            'planes' => [],
            'tipos_beneficiario' => DB::table('tb_beneficiario')
                ->orderBy('tipo')
                ->get(['id_tipo_beneficiario as id', 'tipo as nombre']),
        ];
    }

    /**
     * Internaciones sin anular que cumplen los filtros, con su situación a una fecha ya resuelta.
     * No aplica el período: cada indicador lo mira a su manera.
     */
    protected function internaciones(object $f, string $fecha): \Generator
    {
        $filas = $this->consultaBase($f)->get();
        $egresos = $this->egresosPorAfiliado();
        $prorrogas = $this->prorrogasPorAfiliado();

        foreach ($filas as $fila) {
            $i = $this->completar($fila, $fecha, $egresos[$fila->dni] ?? [], $prorrogas[$fila->dni] ?? []);
            $coincide = (!$f->estados || in_array($i->estado, $f->estados, true))
                && (!$f->auditores || in_array($i->cod_auditor, $f->auditores, true))
                && ($f->estado_hospitalario === null || $i->situacion === $f->estado_hospitalario)
                && ($f->prorrogas === null || $i->es_prorroga === (bool) $f->prorrogas)
                && ($f->dias_desde === null || ($i->dias !== null && $i->dias >= $f->dias_desde))
                && ($f->dias_hasta === null || ($i->dias !== null && $i->dias <= $f->dias_hasta));
            if ($coincide) {
                yield $i;
            }
        }
    }

    private function consultaBase(object $f)
    {
        // Hay DNI repetidos en el padrón: se toma el registro activo y, entre iguales, el último
        $padron = DB::table('tb_padron')
            ->whereIn('dni', DB::table('tb_internaciones')->distinct()->select('dni_afiliado'))
            ->select(['dni', 'id_delegacion', 'id_tipo_beneficiario', 'cuil_benef', 'apellidos', 'nombre'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY dni ORDER BY activo DESC, id DESC) as orden');

        // Si se reseteó y se volvió a auditar, vale la última auditoría
        $auditorias = DB::table('tb_internaciones_auditadas')
            ->select(['cod_internacion', 'fecha_autoriza', 'dias_autoriza', 'cod_usuario'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY cod_internacion ORDER BY id_autorizacion DESC) as orden');

        $texto = fn ($columna) => "COALESCE(NULLIF(TRIM($columna), ''), ?)";

        return DB::table('tb_internaciones as i')
            ->leftJoinSub($padron, 'x', fn ($j) => $j->on('x.dni', '=', 'i.dni_afiliado')->where('x.orden', 1))
            ->leftJoinSub($auditorias, 'a', fn ($j) => $j->on('a.cod_internacion', '=', 'i.cod_internacion')->where('a.orden', 1))
            ->leftJoin('tb_usuarios as aud', 'aud.cod_usuario', '=', 'a.cod_usuario')
            ->leftJoin('tb_sindicatos as s', 's.cod_sindicato', '=', 'x.id_delegacion')
            ->leftJoin('tb_beneficiario as b', 'b.id_tipo_beneficiario', '=', 'x.id_tipo_beneficiario')
            ->leftJoin('tb_prestador as p', 'p.cod_prestador', '=', 'i.cod_prestador')
            ->leftJoin('tb_tipo_internacion as ti', 'ti.cod_tipo_internacion', '=', 'i.cod_tipo_internacion')
            ->leftJoin('tb_tipo_diagnostico_internacion as d', 'd.cod_tipo_diagnostico', '=', 'i.cod_tipo_diagnostico')
            ->leftJoin('tb_tipo_egreso_internacion as te', 'te.cod_tipo_egreso', '=', 'i.cod_tipo_egreso')
            ->where('i.cod_tipo_estado', '<>', self::ANULADA)
            ->when($f->filiales, fn ($q) => $q->whereIn('x.id_delegacion', $f->filiales))
            ->when($f->prestadores, fn ($q) => $q->whereIn('i.cod_prestador', $f->prestadores))
            ->when($f->usuarios, fn ($q) => $q->whereIn('i.cod_usuario_registra', $f->usuarios))
            ->when($f->tipos_internacion, fn ($q) => $q->whereIn('i.cod_tipo_internacion', $f->tipos_internacion))
            ->when($f->diagnosticos, fn ($q) => $q->whereIn('i.cod_tipo_diagnostico', $f->diagnosticos))
            ->when($f->tipos_egreso, fn ($q) => $q->whereIn('i.cod_tipo_egreso', $f->tipos_egreso))
            ->when($f->tipos_beneficiario, fn ($q) => $q->whereIn('x.id_tipo_beneficiario', $f->tipos_beneficiario))
            ->when($f->edad_desde !== null, fn ($q) => $q->whereRaw('CAST(i.edad_afiliado AS UNSIGNED) >= ?', [$f->edad_desde]))
            ->when($f->edad_hasta !== null, fn ($q) => $q->whereRaw('CAST(i.edad_afiliado AS UNSIGNED) <= ?', [$f->edad_hasta]))
            ->when($f->profesional !== null, fn ($q) => $q->where('i.medico_prescribiente', 'like', '%' . $f->profesional . '%'))
            ->when($f->afiliado !== null, fn ($q) => $q->where(fn ($w) => is_numeric($f->afiliado)
                ? $w->where('i.dni_afiliado', 'like', $f->afiliado . '%')
                : $w->whereRaw("CONCAT_WS(' ', TRIM(x.apellidos), TRIM(x.nombre)) LIKE ?", ['%' . $f->afiliado . '%'])))
            ->orderByDesc('i.fecha_ingresa')
            ->orderByDesc('i.cod_internacion')
            ->select([
                'i.cod_internacion', 'i.num_internacion', 'i.dni_afiliado as dni', 'i.fecha_internacion', 'i.fecha_ingresa',
                'i.fecha_egreso', 'i.cantidad_dias', 'i.cod_tipo_estado', 'i.edad_afiliado',
                'i.medico_prescribiente', 'x.cuil_benef', 'x.apellidos', 'x.nombre', 'b.tipo as beneficiario',
                'a.fecha_autoriza', 'a.dias_autoriza', 'a.cod_usuario as cod_auditor', 'aud.nombre_apellidos as auditor',
                'te.descripcion as tipo_egreso',
            ])
            // Mismos nombres que en OSPF, para no tocar los cálculos
            ->selectRaw("CASE WHEN TRIM(i.cerrar) = 'SI' THEN '1' ELSE '0' END as cerrar_internacion")
            ->selectRaw('NULL as fecha_actualiza, NULL as creada, NULL as resuelta')
            ->selectRaw($texto('s.nombre_sindicato') . ' as delegacion', [self::SIN_FILIAL])
            ->selectRaw($texto('p.razon_social') . ' as institucion', [self::SIN_DATO])
            ->selectRaw($texto('ti.descripcion') . ' as tipo', [self::SIN_DATO])
            ->selectRaw('UPPER(' . $texto('d.descripcion') . ') as diagnostico', [self::SIN_DATO]);
    }

    /** Egresos de cada afiliado, sin los filtros de la pantalla: la internación anterior puede no cumplirlos. */
    private function egresosPorAfiliado(): array
    {
        return DB::table('tb_internaciones')
            ->whereNotIn('cod_tipo_estado', [self::NO_AUTORIZADA, self::ANULADA])
            ->where('fecha_ingresa', '>=', self::FECHA_MINIMA)
            ->whereColumn('fecha_egreso', '>=', 'fecha_ingresa')
            ->get(['dni_afiliado', 'cod_internacion', 'fecha_egreso'])
            ->groupBy('dni_afiliado')
            ->all();
    }

    /** Días autorizados por prórrogas de cada afiliado, en orden de ingreso. Son trámites aparte, sin vínculo con la internación. */
    private function prorrogasPorAfiliado(): array
    {
        $auditorias = DB::table('tb_internaciones_auditadas')
            ->select(['cod_internacion', 'dias_autoriza'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY cod_internacion ORDER BY id_autorizacion DESC) as orden');

        return DB::table('tb_internaciones as i')
            ->join('tb_tipo_egreso_internacion as te', 'te.cod_tipo_egreso', '=', 'i.cod_tipo_egreso')
            ->joinSub($auditorias, 'a', fn ($j) => $j->on('a.cod_internacion', '=', 'i.cod_internacion')->where('a.orden', 1))
            ->where('i.cod_tipo_estado', self::AUTORIZADA)
            ->where('i.fecha_ingresa', '>=', self::FECHA_MINIMA)
            ->whereRaw('TRIM(te.descripcion) = ?', [self::TIPO_EGRESO_PRORROGA])
            ->orderBy('i.fecha_ingresa')
            ->orderBy('i.cod_internacion')
            ->get(['i.dni_afiliado', 'i.fecha_ingresa', 'a.dias_autoriza'])
            ->groupBy('dni_afiliado')
            ->all();
    }

    private function completar(object $i, string $fecha, iterable $egresos, iterable $prorrogas): object
    {
        $resuelta = in_array((int) $i->cod_tipo_estado, [self::AUTORIZADA, self::NO_AUTORIZADA], true);
        $i->dias_solicitados = (int) $i->cantidad_dias;
        $i->dias_autorizados = $resuelta && $i->dias_autoriza !== null ? (int) $i->dias_autoriza : null;
        $i->cod_auditor = $resuelta && $i->cod_auditor !== null ? (int) $i->cod_auditor : null;
        $i->fecha_resolucion = $resuelta && $i->fecha_autoriza ? substr($i->fecha_autoriza, 0, 10) : null;

        $i->estado = (int) $i->cod_tipo_estado;
        if ($i->estado === self::AUTORIZADA && $i->dias_autorizados !== null && $i->dias_autorizados < $i->dias_solicitados) {
            $i->estado = self::PARCIAL;
        }
        $i->rechazada = $i->estado === self::NO_AUTORIZADA;
        $i->es_prorroga = trim((string) $i->tipo_egreso) === self::TIPO_EGRESO_PRORROGA;

        $i->ingreso = $i->fecha_ingresa >= self::FECHA_MINIMA ? $i->fecha_ingresa : null;
        $i->fecha_invalida = $i->ingreso === null || ($i->fecha_egreso !== null && $i->fecha_egreso < $i->ingreso);
        $i->egreso = $i->fecha_invalida ? null : $i->fecha_egreso;
        $i->vencimiento = $i->ingreso !== null && !$i->rechazada
            ? Carbon::parse($i->ingreso)->addDays($i->dias_autorizados ?? $i->dias_solicitados)->format('Y-m-d')
            : null;

        $i->situacion = $this->situacion($i, $fecha);
        $i->dias = null;
        if ($i->situacion === self::EGRESADO) {
            $i->dias = $this->diasEntre($i->ingreso, $i->egreso);
        } elseif ($i->situacion === self::INTERNADO) {
            $i->dias = $this->diasEntre($i->ingreso, $fecha);
        }

        $i->reinternacion = !$i->rechazada && !$i->es_prorroga && $i->ingreso !== null
            && $this->tieneEgresoPrevio($i, $egresos);
        $i->horas_auditoria = $resuelta && $i->creada && $i->resuelta && $i->resuelta >= $i->creada
            ? (strtotime($i->resuelta) - strtotime($i->creada)) / 3600
            : null;

        // La que se carga antes del ingreso no tiene demora
        $demora = $i->ingreso !== null && $i->fecha_internacion > $i->ingreso
            ? $this->diferencia($i->ingreso, $i->fecha_internacion)
            : 0;
        $i->dias_demora = $i->ingreso !== null && $i->fecha_internacion !== null && $demora <= self::DEMORA_MAXIMA ? $demora : null;

        $this->completarCobertura($i, $fecha, $prorrogas);

        return $i;
    }

    /** La prórroga no se mide aparte: sus días autorizados suman a la cobertura de la internación que prolonga. */
    private function completarCobertura(object $i, string $fecha, iterable $prorrogas): void
    {
        $i->dias_sin_cobertura = null;
        $i->cobertura_vencida = false;
        if ($i->rechazada || $i->es_prorroga || $i->ingreso === null) {
            return;
        }

        $cubiertos = $i->dias_autorizados ?? 0;
        $hasta = Carbon::parse($i->ingreso)->addDays($cubiertos)->format('Y-m-d');
        foreach ($prorrogas as $prorroga) {
            // Prolonga esta internación si empieza durante la estadía o antes de que venza lo ya cubierto
            if ($prorroga->fecha_ingresa >= $i->ingreso && $prorroga->fecha_ingresa <= max($hasta, (string) $i->egreso)) {
                $cubiertos += (int) $prorroga->dias_autoriza;
                $hasta = Carbon::parse($hasta)->addDays((int) $prorroga->dias_autoriza)->format('Y-m-d');
            }
        }

        if ($i->dias !== null) {
            $i->dias_sin_cobertura = max(0, $i->dias - $cubiertos);
        }
        $i->cobertura_vencida = !$i->fecha_invalida && $i->egreso === null && $i->dias_autorizados !== null
            && (string) $i->cerrar_internacion !== '1' && $hasta < $fecha;
    }

    /** Situación hospitalaria a una fecha; es independiente del estado de la autorización. */
    private function situacion(object $i, string $fecha): ?string
    {
        if ($i->rechazada) {
            return null;
        }
        if ($i->fecha_invalida || $i->ingreso > $fecha) {
            return self::SIN_CONFIRMAR;
        }
        if ($i->egreso !== null) {
            return $i->egreso <= $fecha ? self::EGRESADO : self::INTERNADO;
        }

        // Marcada como cerrada pero sin fecha: no se sabe cuándo egresó
        return $i->vencimiento >= $fecha && (string) $i->cerrar_internacion !== '1' ? self::INTERNADO : self::SIN_CONFIRMAR;
    }

    private function tieneEgresoPrevio(object $i, iterable $egresos): bool
    {
        foreach ($egresos as $anterior) {
            // Los ingresos del mismo día del egreso son la misma internación cargada en más de un trámite
            if ((int) $anterior->cod_internacion !== (int) $i->cod_internacion && $anterior->fecha_egreso < $i->ingreso
                && $this->diferencia($anterior->fecha_egreso, $i->ingreso) <= self::DIAS_REINTERNACION) {
                return true;
            }
        }

        return false;
    }

    protected function cumple(object $i, string $indicador, object $f): bool
    {
        $enPeriodo = fn (?string $fecha) => $fecha !== null && $fecha >= $f->desde && $fecha <= $f->hasta;
        if (in_array($indicador, self::DEL_PERIODO, true) && !$enPeriodo($this->fechaDe($i, $f->criterio))) {
            return false;
        }

        switch ($indicador) {
            case 'total':
                return true;
            case 'autorizadas':
                return $i->estado === self::AUTORIZADA;
            case 'parciales':
                return $i->estado === self::PARCIAL;
            case 'rechazadas':
                return $i->rechazada;
            case 'pendientes':
                return $i->estado === self::PENDIENTE;
            case 'documentacion':
                // En Alba y OSV no existe el estado "pendiente de documentación"
                return false;
            case 'finalizadas':
                return $i->situacion === self::EGRESADO;
            case 'prolongadas':
                return $i->dias !== null && $i->dias > $f->dias_prolongada;
            case 'reinternaciones':
                return $i->reinternacion;
            case 'prorrogas':
                return $i->es_prorroga;
            case 'prorrogas_autorizadas':
                return $i->es_prorroga && in_array($i->estado, [self::AUTORIZADA, self::PARCIAL], true);
            case 'auditadas':
                return $i->horas_auditoria !== null;
            case 'cobertura_vencida':
                return $i->cobertura_vencida;
            case 'sin_cobertura':
                return $i->dias_sin_cobertura > 0;
            case 'internados':
                return $i->situacion === self::INTERNADO;
            case 'sin_confirmar':
                return $i->situacion === self::SIN_CONFIRMAR;
            case 'ingresos':
                return !$i->rechazada && !$i->es_prorroga && $enPeriodo($i->ingreso);
            case 'egresos':
                return !$i->rechazada && !$i->es_prorroga && $enPeriodo($i->egreso);
            default:
                return false;
        }
    }

    private function cumpleCenso(object $i, string $indicador, string $fecha): bool
    {
        // Lo que todavía no había ingresado no forma parte del censo de esa fecha
        if ($i->rechazada || ($i->ingreso !== null && $i->ingreso > $fecha)) {
            return false;
        }
        $movimiento = fn (?string $dia) => !$i->es_prorroga && $dia === $fecha;

        switch ($indicador) {
            case 'internados':
                return $i->situacion === self::INTERNADO;
            case 'sin_confirmar':
                return $i->situacion === self::SIN_CONFIRMAR;
            case 'ingresos':
                return $movimiento($i->ingreso);
            case 'egresos':
                return $movimiento($i->egreso);
            case 'censo':
                return $i->situacion !== self::EGRESADO || $i->egreso === $fecha;
            default:
                return false;
        }
    }

    private function fechaDe(object $i, string $criterio): ?string
    {
        switch ($criterio) {
            case 'egreso':
                return $i->egreso;
            case 'carga':
                return $i->fecha_internacion;
            case 'resolucion':
                return $i->fecha_resolucion;
            default:
                return $i->ingreso;
        }
    }

    protected function claveDe(object $i, string $agrupacion): string
    {
        switch ($agrupacion) {
            case 'edad':
                return $this->rangoEdad($i->edad_afiliado);
            case 'estado':
                return (string) $i->estado;
            case 'hospitalario':
                return (string) ($i->situacion ?? 'no_corresponde');
            case 'tipo_egreso':
                return trim((string) $i->tipo_egreso) ?: self::SIN_DATO;
            default:
                return $i->$agrupacion;
        }
    }

    private function rangoEdad(?string $edad): string
    {
        if (!is_numeric($edad)) {
            return 'Sin edad';
        }
        foreach (self::EDADES as $rango => $maxima) {
            if ((int) $edad <= $maxima) {
                return $rango;
            }
        }

        return array_key_last(self::EDADES);
    }

    /** Días de internación: los que ingresan y egresan el mismo día cuentan 1. */
    private function diasEntre(string $desde, string $hasta): int
    {
        return max(1, $this->diferencia($desde, $hasta));
    }

    private function diferencia(string $desde, string $hasta): int
    {
        return Carbon::parse($desde)->diffInDays(Carbon::parse($hasta));
    }

    private function sumarDia(array &$evolucion, string $fecha, string $campo, int $cantidad): void
    {
        $evolucion[$fecha] = $evolucion[$fecha] ?? [
            'fecha' => $fecha, 'internaciones' => 0, 'ingresos' => 0, 'egresos' => 0, 'dias_solicitados' => 0, 'dias_autorizados' => 0,
        ];
        $evolucion[$fecha][$campo] += $cantidad;
    }

    private function pares(array $cantidades): array
    {
        return array_map(
            fn ($clave, $cantidad) => ['nombre' => (string) $clave, 'cantidad' => $cantidad],
            array_keys($cantidades),
            $cantidades
        );
    }

    private function paraGrilla(array $filas): array
    {
        $estados = DB::table('tb_tipo_estado_prestacion')->pluck('descripcion', 'cod_tipo_estado');

        return array_map(fn ($i) => [
            'cod_internacion' => (int) $i->cod_internacion,
            'num_internacion' => $i->num_internacion,
            'dni' => $i->dni,
            'numero_afiliado' => $i->cuil_benef,
            'afiliado' => trim(trim((string) $i->apellidos) . ' ' . trim((string) $i->nombre)) ?: null,
            'edad' => is_numeric($i->edad_afiliado) ? (int) $i->edad_afiliado : null,
            'beneficiario' => $i->beneficiario,
            'delegacion' => $i->delegacion,
            'institucion' => $i->institucion,
            'profesional' => trim((string) $i->medico_prescribiente) ?: null,
            'tipo' => $i->tipo,
            'diagnostico' => $i->diagnostico,
            'fecha_ingreso' => $i->fecha_ingresa,
            'fecha_egreso' => $i->fecha_egreso,
            'fecha_invalida' => $i->fecha_invalida,
            'tipo_egreso' => $i->fecha_egreso !== null || $i->es_prorroga ? $i->tipo_egreso : null,
            'dias' => $i->dias,
            'dias_solicitados' => $i->dias_solicitados,
            'dias_autorizados' => $i->dias_autorizados,
            // Sin auditar no hay cobertura autorizada que venza
            'vencimiento' => $i->dias_autorizados !== null ? $i->vencimiento : null,
            'situacion' => $i->situacion,
            'cod_estado' => $i->estado,
            'estado' => $estados[$i->estado] ?? null,
            'auditor' => $i->cod_auditor !== null ? $i->auditor : null,
            'horas_auditoria' => $i->horas_auditoria !== null ? round($i->horas_auditoria, 1) : null,
            'es_prorroga' => $i->es_prorroga,
            'reinternacion' => $i->reinternacion,
            'actualizada' => $i->fecha_actualiza,
        ], $filas);
    }
}
