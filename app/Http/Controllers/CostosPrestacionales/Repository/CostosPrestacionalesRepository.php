<?php

namespace App\Http\Controllers\CostosPrestacionales\Repository;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Costos prestacionales por obra social, tipo de prestación y prestador (R-00000755). Solo lectura.
 *
 * Copia del módulo de OSPF (que compara filiales) con las diferencias de Alba y OSV:
 * - Compara obras sociales (tb_padron.id_locatario → tb_locatorio), como en COQSA.
 * - El costo es lo liquidado (importe aprobado de cada práctica), discapacidad, reintegros,
 *   prótesis y medicación de alto costo. Lo autorizado se muestra en su propia columna y no
 *   suma al costo: ver ConsumoRepository.
 * - Los prestadores salen de las facturas liquidadas, igual que en OSPF.
 * - Los tipos de prestación llevan cantidad y coseguro de autorizaciones y bonos, igual que en OSPF.
 */
class CostosPrestacionalesRepository
{
    public const MAX_MESES = 12;
    public const SIN_OBRA_SOCIAL = 'SIN OBRA SOCIAL';
    public const SIN_PRESTADOR = 'SIN PRESTADOR IDENTIFICADO';
    /** Lo que suma al costo, en el orden en que se muestra. */
    public const ORIGENES = [
        ConsumoRepository::LIQUIDADO => 'Liquidado',
        ConsumoRepository::DISCAPACIDAD => 'Discapacidad',
        ConsumoRepository::REINTEGROS => 'Reintegros',
        ConsumoRepository::PROTESIS => 'Prótesis',
        ConsumoRepository::ALTO_COSTO => 'Medicación de alto costo',
    ];
    /** Se muestra al lado del costo, sin sumarlo. */
    public const AUTORIZADO = ConsumoRepository::AUTORIZADO;
    public const NOMBRE_AUTORIZADO = 'Autorizado';
    private const TOP_PRESTADORES = 10;
    private const LOTE = 5000;

    private $consumo;
    private $clasificador;

    public function __construct()
    {
        $this->consumo = new ConsumoRepository();
        $this->clasificador = new ClasificadorPracticas();
    }

    /** Obras sociales con afiliados activos, para elegir en la pantalla. */
    public function getObrasSociales(): array
    {
        return DB::table('tb_locatorio as o')
            ->whereIn('o.id_locatorio', DB::table('tb_padron')->where('activo', 1)->whereNotNull('id_locatario')->distinct()->pluck('id_locatario'))
            ->orderBy('o.locatorio')
            ->get(['o.id_locatorio', 'o.locatorio'])
            ->map(fn ($o) => ['id' => (int) $o->id_locatorio, 'nombre' => trim((string) $o->locatorio)])
            ->all();
    }

    /** @param object $filtros desde y hasta (AAAA-MM-DD), meses (AAAA-MM) y obras_sociales (ids; vacío = todas) */
    public function getResumen(object $filtros): array
    {
        $padron = $this->getPadron($filtros);
        $consumo = $this->getConsumo($filtros, $padron);
        $obras = $this->porObraSocial($padron, $consumo, $this->getOrdenes($filtros, $padron), count($filtros->meses));
        $prestadores = $this->porPrestador($consumo);

        return [
            'meta' => [
                'desde' => $filtros->meses[0],
                'hasta' => end($filtros->meses),
                'meses' => count($filtros->meses),
                'generado' => Carbon::now('America/Argentina/Buenos_Aires')->format('d/m/Y H:i'),
            ],
            'origenes' => array_map(fn ($id, $nombre) => ['id' => $id, 'nombre' => $nombre], array_keys(self::ORIGENES), self::ORIGENES),
            'obras_sociales' => $obras['filas'],
            'total' => $obras['total'],
            'tipos' => $this->getTipos($filtros, $padron),
            'prestadores' => array_slice($prestadores, 0, self::TOP_PRESTADORES),
            'cantidad_prestadores' => count($prestadores),
            'alcance' => $this->getLimitaciones(),
        ];
    }

    /** Autorizaciones autorizadas o parcialmente autorizadas, sin las anuladas. */
    public function autorizacionesValidas()
    {
        return DB::table('tb_prestaciones_medicas')
            ->whereNull('deleted_at')
            ->whereIn('cod_tipo_estado', ConsumoRepository::AUTORIZACION_VIGENTE);
    }

    /** Bonos vigentes (los anulados quedan en 0). */
    public function bonosValidos()
    {
        return DB::table('tb_bonos_medicos')->where('vigente', 1);
    }

    /**
     * Cantidad y coseguro por tipo de prestación, de las prácticas autorizadas y los bonos de los
     * afiliados del padrón recibido. El coseguro de la cabecera se reparte entre sus prácticas en
     * proporción, para que el total cierre con lo autorizado.
     */
    private function getTipos(object $filtros, array $padron): array
    {
        $rango = [$filtros->desde . ' 00:00:00', $filtros->hasta . ' 23:59:59'];
        $filas = $this->autorizacionesValidas()
            ->from('tb_prestaciones_medicas as p')
            ->join('tb_prestaciones_medicas_detalle as d', 'd.cod_prestacion', '=', 'p.cod_prestacion')
            ->leftJoin('tb_prestacion_medicas_detalle_tramite as tr', 'tr.id_detalle_tramite', '=', 'p.id_detalle_tramite')
            ->where(fn ($q) => $q->whereNull('d.estado_autoriza')->orWhere('d.estado_autoriza', '<>', 'NO'))
            ->whereBetween('p.fecha_registra', $rango)
            ->get(['p.cod_prestacion', 'p.dni_afiliado', 'p.monto_pagar as total', 'tr.id_tipo_tramite as tramite', 'd.id_identificador_practica as id_practica', 'd.monto_pagar']);

        $porTramite = [];
        foreach ($filas as $f) {
            $t = $porTramite[$f->cod_prestacion] ?? [0, 0];
            $porTramite[$f->cod_prestacion] = [$t[0] + (float) $f->monto_pagar, $t[1] + 1];
        }
        $practicas = $this->getPracticas($filas->pluck('id_practica')->filter()->unique()->all());

        $tipos = [];
        foreach (ClasificadorPracticas::CATEGORIAS as $tipo) {
            $tipos[$tipo] = ['tipo' => $tipo, 'cantidad' => 0, 'importe' => 0];
        }
        foreach ($filas as $f) {
            if (!isset($padron[ConsumoRepository::dni($f->dni_afiliado)])) {
                continue;
            }
            [$tipo] = $this->clasificar($practicas[$f->id_practica] ?? null, $f->tramite);
            [$suma, $lineas] = $porTramite[$f->cod_prestacion];
            $tipos[$tipo]['cantidad']++;
            $tipos[$tipo]['importe'] += (float) $f->total * ($suma > 0 ? (float) $f->monto_pagar / $suma : 1 / $lineas);
        }

        $this->bonosValidos()
            ->whereBetween('fecha_registra', $rango)
            ->get(['dni_afiliado', 'costo_bono'])
            ->each(function ($b) use (&$tipos, $padron) {
                if (isset($padron[ConsumoRepository::dni($b->dni_afiliado)])) {
                    $tipos[ClasificadorPracticas::CONSULTAS]['cantidad']++;
                    $tipos[ClasificadorPracticas::CONSULTAS]['importe'] += (float) $b->costo_bono;
                }
            });

        $tipos = array_values(array_filter($tipos, fn ($t) => $t['cantidad'] > 0));
        $total = array_sum(array_column($tipos, 'importe'));
        usort($tipos, fn ($a, $b) => $b['importe'] <=> $a['importe']);

        return array_map(function ($t) use ($total) {
            $t['participacion'] = $total > 0 ? round($t['importe'] / $total * 100, 2) : 0;
            $t['importe'] = round($t['importe'], 2);

            return $t;
        }, $tipos);
    }

    /**
     * Tipo de una práctica: [tipo, regla]. Sin práctica cargada va a "Otras".
     *
     * @param object|null $practica fila de getPracticas()
     */
    public function clasificar($practica, $tramite): array
    {
        return $practica === null
            ? [ClasificadorPracticas::OTRAS, 'Sin práctica cargada']
            : $this->clasificador->clasificar(
                $practica->codigo,
                $practica->nombre,
                $practica->seccion,
                $practica->clave,
                $practica->id_nomenclador !== null ? (int) $practica->id_nomenclador : null,
                false,
                $tramite !== null ? (int) $tramite : null
            );
    }

    /**
     * Prácticas del nomenclador con lo que necesita el clasificador: [id_identificador_practica => fila].
     *
     * @param array|null $ids null = todas
     */
    public function getPracticas(?array $ids = null): array
    {
        $consulta = fn () => DB::table('tb_practicas_matriz as pm')
            ->leftJoin('tb_practica_secciones as s', 's.id_seccion', '=', 'pm.id_seccion')
            ->leftJoin('tb_practica_padres as pp', 'pp.id_padre', '=', 'pm.id_padre')
            ->select([
                'pm.id_identificador_practica as id', DB::raw('TRIM(pm.codigo_practica) as codigo'), DB::raw('TRIM(pm.nombre_practica) as nombre'),
                's.descripcion as seccion', 's.id_nomenclador', 'pp.clave',
            ]);

        if ($ids === null) {
            return $consulta()->get()->keyBy('id')->all();
        }
        $practicas = [];
        foreach (array_chunk(array_values($ids), self::LOTE) as $lote) {
            $practicas += $consulta()->whereIn('pm.id_identificador_practica', $lote)->get()->keyBy('id')->all();
        }

        return $practicas;
    }

    /**
     * Afiliados de las obras sociales elegidas: [dni sin ceros a la izquierda => datos]. Entran
     * también los inactivos, porque pueden tener consumo. Si el DNI está repetido queda el activo
     * más nuevo.
     *
     * "vigente" es activo hoy y con alta hasta el cierre del período. No se usa la fecha de baja
     * porque no se puede reconstruir el padrón de un mes anterior.
     */
    public function getPadron(object $filtros): array
    {
        $nombres = DB::table('tb_locatorio')->pluck('locatorio', 'id_locatorio');
        $elegidas = array_flip($filtros->obras_sociales);

        $padron = [];
        $filas = DB::table('tb_padron')
            ->orderBy('activo')
            ->orderBy('id')
            ->get(['dni', 'cuil_benef', 'cuil_tit', 'apellidos', 'nombre', 'id_locatario', 'id_parentesco', 'fe_nac', 'fe_alta', 'activo']);
        foreach ($filas as $i => $f) {
            unset($filas[$i]);
            $dni = ConsumoRepository::dni($f->dni);
            if ($dni === '') {
                continue;
            }
            $cuil = trim((string) $f->cuil_benef);
            $padron[$dni] = [
                'dni' => trim((string) $f->dni),
                'cuil' => $cuil,
                'cuil_titular' => trim((string) $f->cuil_tit) ?: $cuil,
                'nombre' => trim($f->apellidos . ' ' . $f->nombre),
                'id_obra_social' => $f->id_locatario,
                'obra_social' => trim((string) ($nombres[$f->id_locatario] ?? '')) ?: self::SIN_OBRA_SOCIAL,
                'parentesco' => $f->id_parentesco,
                'nacimiento' => $f->fe_nac,
                'alta' => $f->fe_alta,
                'vigente' => (int) $f->activo === 1 && ($f->fe_alta === null || $f->fe_alta <= $filtros->hasta),
            ];
        }

        // Se filtra al final: si un DNI está repetido, manda la obra social del registro que quedó
        return $elegidas
            ? array_filter($padron, fn ($a) => $a['id_obra_social'] !== null && isset($elegidas[$a['id_obra_social']]))
            : $padron;
    }

    /**
     * Consumo del período de los afiliados del padrón recibido:
     * - afiliados: [dni => [mes => [origen => monto]]], con el mes en que entró en el período
     * - facturas: [id_factura => ['monto', 'lineas', 'mes', 'afiliados' => [dni => true]]]
     */
    public function getConsumo(object $filtros, array $padron): array
    {
        $afiliados = [];
        $facturas = [];
        $this->consumo->recorrerConsumo(
            $filtros->desde,
            $filtros->hasta,
            function ($dni, $fecha, $monto, $origen, $fechaPeriodo, $idFactura) use (&$afiliados, &$facturas, $padron) {
                if (!isset($padron[$dni])) {
                    return;
                }
                $mes = substr($fechaPeriodo, 0, 7);
                $afiliados[$dni][$mes][$origen] = ($afiliados[$dni][$mes][$origen] ?? 0) + $monto;

                if ($idFactura !== null) {
                    $facturas[$idFactura] = $facturas[$idFactura] ?? ['monto' => 0, 'lineas' => 0, 'mes' => $mes, 'afiliados' => []];
                    $facturas[$idFactura]['monto'] += $monto;
                    $facturas[$idFactura]['lineas']++;
                    $facturas[$idFactura]['afiliados'][$dni] = true;
                }
            }
        );

        return ['afiliados' => $afiliados, 'facturas' => $facturas];
    }

    /** Autorizaciones solicitadas y autorizadas, y bonos, por afiliado y mes: [dni => [mes => cantidades]]. */
    public function getOrdenes(object $filtros, array $padron): array
    {
        $rango = [$filtros->desde . ' 00:00:00', $filtros->hasta . ' 23:59:59'];
        $mes = "DATE_FORMAT(fecha_registra, '%Y-%m')";
        $ordenes = [];
        $sumar = function ($filas) use (&$ordenes, $padron) {
            foreach ($filas as $f) {
                $dni = ConsumoRepository::dni($f->dni_afiliado);
                if (!isset($padron[$dni])) {
                    continue;
                }
                $o = $ordenes[$dni][$f->mes] ?? ['solicitadas' => 0, 'autorizadas' => 0, 'bonos' => 0];
                $ordenes[$dni][$f->mes] = [
                    'solicitadas' => $o['solicitadas'] + (int) $f->solicitadas,
                    'autorizadas' => $o['autorizadas'] + (int) $f->autorizadas,
                    'bonos' => $o['bonos'] + (int) $f->bonos,
                ];
            }
        };

        // Las anuladas también se solicitaron: van sin el filtro de borrado
        $sumar(DB::table('tb_prestaciones_medicas')
            ->whereBetween('fecha_registra', $rango)
            ->groupBy('dni_afiliado', DB::raw($mes))
            ->get(['dni_afiliado', DB::raw("$mes as mes"), DB::raw('COUNT(*) as solicitadas'), DB::raw('0 as autorizadas'), DB::raw('0 as bonos')]));
        $sumar($this->autorizacionesValidas()
            ->whereBetween('fecha_registra', $rango)
            ->groupBy('dni_afiliado', DB::raw($mes))
            ->get(['dni_afiliado', DB::raw("$mes as mes"), DB::raw('0 as solicitadas'), DB::raw('COUNT(*) as autorizadas'), DB::raw('0 as bonos')]));
        $sumar($this->bonosValidos()
            ->whereBetween('fecha_registra', $rango)
            ->groupBy('dni_afiliado', DB::raw($mes))
            ->get(['dni_afiliado', DB::raw("$mes as mes"), DB::raw('0 as solicitadas'), DB::raw('0 as autorizadas'), DB::raw('COUNT(*) as bonos')]));

        return $ordenes;
    }

    /** Costo de un mes o de un período: [origen => monto], sin lo autorizado. */
    public static function costo(array $origenes): float
    {
        return array_sum(array_intersect_key($origenes, self::ORIGENES));
    }

    /** Indicadores de cada obra social, de mayor a menor costo, y su total: ['filas' => [], 'total' => []]. */
    public function porObraSocial(array $padron, array $consumo, array $ordenes, int $meses): array
    {
        $vacia = ['titulares' => 0, 'beneficiarios' => 0, 'con_consumo' => 0, 'solicitadas' => 0, 'autorizadas' => 0, 'bonos' => 0]
            + array_fill_keys(array_keys(self::ORIGENES), 0) + [self::AUTORIZADO => 0];
        $obras = [];
        $total = $vacia;
        $sumar = function (string $obra, string $campo, $valor) use (&$obras, &$total, $vacia) {
            $obras[$obra] = $obras[$obra] ?? $vacia;
            $obras[$obra][$campo] += $valor;
            $total[$campo] += $valor;
        };

        foreach ($padron as $a) {
            if ($a['vigente']) {
                $sumar($a['obra_social'], 'beneficiarios', 1);
                if ($a['parentesco'] === '00') {
                    $sumar($a['obra_social'], 'titulares', 1);
                }
            }
        }
        foreach ($consumo['afiliados'] as $dni => $porMes) {
            $sumar($padron[$dni]['obra_social'], 'con_consumo', 1);
            foreach ($porMes as $origenes) {
                foreach ($origenes as $origen => $monto) {
                    $sumar($padron[$dni]['obra_social'], $origen, $monto);
                }
            }
        }
        foreach ($ordenes as $dni => $porMes) {
            foreach ($porMes as $cantidades) {
                foreach ($cantidades as $campo => $cantidad) {
                    $sumar($padron[$dni]['obra_social'], $campo, $cantidad);
                }
            }
        }

        $costoTotal = self::costo($total);
        $completar = function (string $nombre, array $f) use ($costoTotal, $meses) {
            $costo = self::costo($f);
            foreach ([...array_keys(self::ORIGENES), self::AUTORIZADO] as $origen) {
                $f[$origen] = round($f[$origen], 2);
            }

            return ['obra_social' => $nombre] + $f + [
                'ordenes' => $f['autorizadas'] + $f['bonos'],
                'costo' => round($costo, 2),
                'participacion' => $costoTotal > 0 ? round($costo / $costoTotal * 100, 2) : 0,
                'promedio_mensual' => round($costo / $meses, 2),
                'por_beneficiario' => $f['beneficiarios'] ? round($costo / $f['beneficiarios'], 2) : null,
                'por_beneficiario_mes' => $f['beneficiarios'] ? round($costo / $f['beneficiarios'] / $meses, 2) : null,
            ];
        };

        $filas = array_map($completar, array_map('strval', array_keys($obras)), $obras);
        usort($filas, fn ($a, $b) => [$b['costo'], $b['beneficiarios']] <=> [$a['costo'], $a['beneficiarios']]);

        return ['filas' => $filas, 'total' => $completar('TOTAL', $total)];
    }

    /** Prestadores de las facturas liquidadas, de mayor a menor costo, con su peso en el total. */
    public function porPrestador(array $consumo): array
    {
        $prestadorPorFactura = $this->getPrestadorPorFactura(array_keys($consumo['facturas']));

        $prestadores = [];
        foreach ($consumo['facturas'] as $idFactura => $f) {
            $id = $prestadorPorFactura[$idFactura] ?? 0;
            $prestadores[$id] = $prestadores[$id] ?? ['facturas' => 0, 'liquidaciones' => 0, 'costo' => 0, 'afiliados' => [], 'meses' => []];
            $prestadores[$id]['facturas']++;
            $prestadores[$id]['liquidaciones'] += $f['lineas'];
            $prestadores[$id]['costo'] += $f['monto'];
            $prestadores[$id]['afiliados'] += $f['afiliados'];
            $prestadores[$id]['meses'][$f['mes']] = true;
        }
        uasort($prestadores, fn ($a, $b) => $b['costo'] <=> $a['costo']);

        $fichas = $this->getFichasPrestadores(array_keys($prestadores));
        $total = array_sum(array_column($prestadores, 'costo'));
        $acumulado = 0;
        $filas = [];
        foreach ($prestadores as $id => $p) {
            $acumulado += $p['costo'];
            $filas[] = [
                'id_prestador' => $id,
                'ranking' => count($filas) + 1,
                'prestador' => $fichas[$id]['nombre'] ?? self::SIN_PRESTADOR,
                'domicilio' => $fichas[$id]['domicilio'] ?? null,
                'localidad' => $fichas[$id]['localidad'] ?? null,
                'facturas' => $p['facturas'],
                'liquidaciones' => $p['liquidaciones'],
                'beneficiarios' => count($p['afiliados']),
                'meses' => count($p['meses']),
                'costo' => round($p['costo'], 2),
                'participacion' => $total > 0 ? round($p['costo'] / $total * 100, 2) : 0,
                'acumulado' => $total > 0 ? round($acumulado / $total * 100, 2) : 0,
            ];
        }

        return $filas;
    }

    /** [id_factura => cod_prestador] */
    public function getPrestadorPorFactura(array $facturas): array
    {
        $prestadores = [];
        foreach (array_chunk($facturas, self::LOTE) as $lote) {
            $prestadores += DB::table('tb_facturacion_datos')->whereIn('id_factura', $lote)->pluck('id_prestador', 'id_factura')->all();
        }

        return $prestadores;
    }

    /** [cod_prestador => ['nombre', 'domicilio', 'localidad']] */
    public function getFichasPrestadores(array $ids): array
    {
        $fichas = [];
        foreach (array_chunk($ids, self::LOTE) as $lote) {
            $filas = DB::table('tb_prestador as p')
                ->leftJoin('tb_ubigeo_localidades as l', 'l.cod_localidad', '=', 'p.cod_localidad')
                ->leftJoin('tb_ubigeo_provincias as pr', 'pr.cod_provincia', '=', 'l.cod_provincia')
                ->whereIn('p.cod_prestador', $lote)
                ->get(['p.cod_prestador', 'p.razon_social', 'p.nombre_fantasia', 'p.direccion', 'l.nombre_localidad', 'pr.nombre_provincia']);
            foreach ($filas as $p) {
                $domicilio = trim((string) $p->direccion);
                $fichas[$p->cod_prestador] = [
                    'nombre' => trim((string) $p->razon_social) ?: (trim((string) $p->nombre_fantasia) ?: self::SIN_PRESTADOR),
                    // Muchas fichas tienen guiones de relleno
                    'domicilio' => preg_match('/[\p{L}\d]/u', $domicilio) ? $domicilio : null,
                    'localidad' => implode(', ', array_filter([trim((string) $p->nombre_localidad), trim((string) $p->nombre_provincia)])) ?: null,
                ];
            }
        }

        return $fichas;
    }

    /** Lo que conviene saber al leer los números. Va en la pantalla y en la hoja "Alcance". */
    public function getLimitaciones(): array
    {
        return [
            ['tema' => 'Autorizado', 'detalle' => 'Va en su propia columna y no suma al costo: las liquidaciones no guardan la autorización de la que vienen, así que no se puede saber qué parte ya se facturó. Es el coseguro de la autorización, que es el importe que se carga al autorizar.'],
            ['tema' => 'Obras sociales y prestadores', 'detalle' => 'Los totales no coinciden: el de prestadores es solo lo liquidado. El de obras sociales suma además discapacidad, reintegros, prótesis y medicación de alto costo.'],
            ['tema' => 'Tipo de prestación', 'detalle' => 'Se mide en cantidad y coseguro de las autorizaciones y los bonos. Lo liquidado de cada práctica está en la hoja "Liquidaciones" del Excel.'],
            ['tema' => 'Beneficiarios', 'detalle' => 'Son los activos hoy con alta hasta el cierre del período. No se puede reconstruir el padrón de un mes anterior.'],
            ['tema' => 'Recetas de farmacia', 'detalle' => 'No están incluidas: se liquidan aparte, sin afiliado.'],
        ];
    }
}
