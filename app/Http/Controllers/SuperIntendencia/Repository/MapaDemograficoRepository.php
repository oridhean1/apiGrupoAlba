<?php

namespace App\Http\Controllers\SuperIntendencia\Repository;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Mapa demográfico (R-00000765, copiado de OSPF sin la parte sindical): composición de la
 * población afiliada por sexo, grupo etario, provincia, localidad, condición de afiliación y
 * parentesco, según el padrón elegido:
 * - Super padrón: el del mes pedido. La condición de afiliación sale del padrón propio
 *   (tb_padron), cruzado por CUIL.
 * - Padrón Cygnus: los afiliados activos hoy con alta hasta el fin del mes pedido. La provincia
 *   es la cargada en la ficha.
 * La edad se calcula al cierre del mes pedido.
 *
 * Los filtros se cruzan como en un tablero: el bloque de provincias no aplica el filtro de
 * provincia y el de condiciones no aplica el de condición, para que siempre muestren todas las
 * opciones; el resto de los bloques aplica todos los filtros.
 */
class MapaDemograficoRepository
{
    public const ORIGEN_SUPER = 'super';
    public const ORIGEN_CYGNUS = 'cygnus';

    public const SIN_INFORMAR = 'SIN INFORMAR';
    public const SIN_DATO = 'SIN DATO EN PADRON';

    /** Clave de condición sin dato: en el super padrón, afiliados que no cruzan con tb_padron. */
    public const CONDICION_SIN_DATO = 'SD';

    /** tb_parentesco: titular. El resto son familiares a cargo. */
    private const PARENTESCO_TITULAR = '00';

    /** Último grupo quinquenal de la pirámide: de 65 años en adelante. */
    private const EDAD_ULTIMO_QUINQUENIO = 65;

    /** Cantidad de localidades que se muestran en pantalla (el Excel lleva todas). */
    public const TOP_LOCALIDADES = 10;

    /**
     * Super padrones importados, del más reciente al más antiguo (formato mm/aaaa).
     */
    public function getPeriodos(): array
    {
        $rows = DB::select("
            SELECT periodo
            FROM tb_super_padron
            GROUP BY periodo
            ORDER BY CONCAT(SUBSTRING(periodo, 4, 4), SUBSTRING(periodo, 1, 2)) DESC
        ");

        return array_map(function ($row) {
            return $row->periodo;
        }, $rows);
    }

    /**
     * Todos los bloques del tablero para el período, el origen y los filtros pedidos.
     *
     * @param string $padron  período mm/aaaa (con el padrón Cygnus, el mes de corte)
     * @param array $filtros idProvincia (int|null, 0 = sin informar), condicion (string|null),
     *                       parentesco ('titular'|'familiar'|null)
     */
    public function getDatos(string $padron, array $filtros, ?int $limiteLocalidades = self::TOP_LOCALIDADES, string $origen = self::ORIGEN_SUPER): array
    {
        $fechaEdad = Carbon::createFromFormat('!m/Y', $padron)->endOfMonth()->format('Y-m-d');
        $cygnus = $origen === self::ORIGEN_CYGNUS;

        $rows = $cygnus ? $this->getFilasCygnus($fechaEdad) : $this->getFilasSuper($padron, $fechaEdad);

        return [
            'periodo' => [
                'origen' => $cygnus ? self::ORIGEN_CYGNUS : self::ORIGEN_SUPER,
                'padron' => $padron,
                'poblacion' => $cygnus
                    ? 'Padrón Cygnus, activos con alta hasta el ' . Carbon::parse($fechaEdad)->format('d/m/Y')
                    : "Super padrón {$padron}",
                'fechaEdad' => $fechaEdad,
            ],
            'filtros' => $filtros,
            'resumen' => $this->getResumen($rows, $filtros),
            'piramide' => $this->getPiramide($rows, $filtros),
            'provincias' => $this->getProvincias($rows, $filtros),
            'condiciones' => $this->getCondiciones($rows, $filtros),
            'localidades' => $cygnus
                ? $this->getLocalidadesCygnus($fechaEdad, $filtros, $limiteLocalidades)
                : $this->getLocalidadesSuper($padron, $filtros, $limiteLocalidades),
        ];
    }

    /**
     * Super padrón del mes agrupado por todas las dimensiones del tablero.
     */
    private function getFilasSuper(string $padron, string $fechaEdad): array
    {
        return DB::select("
            SELECT
                pv.id_provincia,
                COALESCE(UPPER(TRIM(pv.nombre)), '" . self::SIN_INFORMAR . "') AS provincia,
                sp.sexo,
                TIMESTAMPDIFF(YEAR, STR_TO_DATE(sp.fe_nac, '%d%m%Y'), ?) AS edad,
                COALESCE(p.id_tipo_beneficiario, '" . self::CONDICION_SIN_DATO . "') AS condicion,
                COALESCE(UPPER(TRIM(b.tipo)), '" . self::SIN_DATO . "') AS nombre_condicion,
                sp.parentesco = '" . self::PARENTESCO_TITULAR . "' AS titular,
                COUNT(*) AS cantidad
            FROM tb_super_padron sp
            LEFT JOIN tb_provincias pv ON pv.id_provincia = CAST(sp.id_prov AS UNSIGNED)
            LEFT JOIN (
                SELECT cuil_benef, MAX(id) AS id
                FROM tb_padron
                GROUP BY cuil_benef
            ) ult ON ult.cuil_benef = sp.cuil_benef
            LEFT JOIN tb_padron p ON p.id = ult.id
            LEFT JOIN tb_beneficiario b ON b.id_tipo_beneficiario = p.id_tipo_beneficiario
            WHERE sp.periodo = ?
            GROUP BY pv.id_provincia, provincia, sp.sexo, edad, condicion, nombre_condicion, titular
        ", [$fechaEdad, $padron]);
    }

    /**
     * Padrón Cygnus al fin del mes agrupado por todas las dimensiones del tablero. Todos los
     * datos salen de tb_padron, sin cruzar con el super padrón.
     */
    private function getFilasCygnus(string $fechaEdad): array
    {
        return DB::select("
            SELECT
                pv.id_provincia,
                COALESCE(UPPER(TRIM(pv.nombre)), '" . self::SIN_INFORMAR . "') AS provincia,
                p.id_sexo AS sexo,
                TIMESTAMPDIFF(YEAR, p.fe_nac, ?) AS edad,
                COALESCE(p.id_tipo_beneficiario, '" . self::CONDICION_SIN_DATO . "') AS condicion,
                COALESCE(UPPER(TRIM(b.tipo)), '" . self::SIN_DATO . "') AS nombre_condicion,
                COALESCE(p.id_parentesco, '') = '" . self::PARENTESCO_TITULAR . "' AS titular,
                COUNT(*) AS cantidad
            " . $this->fromCygnus() . "
            LEFT JOIN tb_beneficiario b ON b.id_tipo_beneficiario = p.id_tipo_beneficiario
            WHERE " . $this->whereCygnus() . "
            GROUP BY pv.id_provincia, provincia, p.id_sexo, edad, condicion, nombre_condicion, titular
        ", [$fechaEdad, $fechaEdad]);
    }

    /**
     * Afiliados del padrón Cygnus con la provincia cargada en su ficha.
     */
    private function fromCygnus(): string
    {
        return "
            FROM tb_padron p
            LEFT JOIN tb_provincias pv ON pv.id_provincia = p.id_provincia";
    }

    /**
     * Activos con alta hasta el fin del mes (un parámetro: la fecha de corte). En OSV fe_alta es
     * datetime: se compara contra el día siguiente para incluir las altas del último día.
     */
    private function whereCygnus(): string
    {
        return "p.activo = 1 AND (p.fe_alta IS NULL OR p.fe_alta < DATE_ADD(?, INTERVAL 1 DAY))";
    }

    private function getResumen(array $rows, array $filtros): array
    {
        $resumen = [
            'total' => 0, 'masculino' => 0, 'femenino' => 0, 'titulares' => 0, 'familiares' => 0,
            'edadPromedio' => 0, 'sinFechaNacimiento' => 0,
        ];
        $sumaEdades = 0;
        $conEdad = 0;

        foreach ($this->filtrar($rows, $filtros) as $row) {
            $cantidad = (int)$row->cantidad;
            $resumen['total'] += $cantidad;
            $resumen[$row->titular ? 'titulares' : 'familiares'] += $cantidad;

            $sexo = $this->sexo($row);
            if ($sexo) {
                $resumen[$sexo] += $cantidad;
            }

            if ($row->edad === null) {
                $resumen['sinFechaNacimiento'] += $cantidad;
            } else {
                $sumaEdades += (int)$row->edad * $cantidad;
                $conEdad += $cantidad;
            }
        }

        $resumen['edadPromedio'] = $conEdad > 0 ? round($sumaEdades / $conEdad, 1) : 0;

        return $resumen;
    }

    private function getPiramide(array $rows, array $filtros): array
    {
        $piramide = [];
        for ($desde = 0; $desde <= self::EDAD_ULTIMO_QUINQUENIO; $desde += 5) {
            $grupo = $desde === self::EDAD_ULTIMO_QUINQUENIO ? "{$desde}+" : sprintf('%d-%d', $desde, $desde + 4);
            $piramide[$desde] = ['grupo' => $grupo, 'masculino' => 0, 'femenino' => 0, 'total' => 0];
        }

        foreach ($this->filtrar($rows, $filtros) as $row) {
            // Sin fecha de nacimiento válida: no entra en ningún grupo etario
            if ($row->edad === null) {
                continue;
            }

            $quinquenio = min(intdiv(max((int)$row->edad, 0), 5) * 5, self::EDAD_ULTIMO_QUINQUENIO);
            $this->sumar($piramide[$quinquenio], $row);
        }

        return array_values($piramide);
    }

    private function getProvincias(array $rows, array $filtros): array
    {
        $provincias = [];

        foreach ($this->filtrar($rows, $filtros, ['idProvincia']) as $row) {
            $id = (int)$row->id_provincia;
            if (!isset($provincias[$id])) {
                $provincias[$id] = ['idProvincia' => $id, 'provincia' => $row->provincia, 'masculino' => 0, 'femenino' => 0, 'total' => 0];
            }
            $this->sumar($provincias[$id], $row);
        }

        return $this->ordenarPorTotal($provincias, 'idProvincia', 0);
    }

    private function getCondiciones(array $rows, array $filtros): array
    {
        $condiciones = [];

        foreach ($this->filtrar($rows, $filtros, ['condicion']) as $row) {
            $id = $row->condicion;
            if (!isset($condiciones[$id])) {
                $condiciones[$id] = ['condicion' => $id, 'nombre' => $row->nombre_condicion, 'masculino' => 0, 'femenino' => 0, 'total' => 0];
            }
            $this->sumar($condiciones[$id], $row);
        }

        return $this->ordenarPorTotal($condiciones, 'condicion', self::CONDICION_SIN_DATO);
    }

    /**
     * Afiliados por localidad, tal como vienen escritas en el super padrón (texto libre).
     * Con $limite null devuelve todas.
     */
    private function getLocalidadesSuper(string $padron, array $filtros, ?int $limite): array
    {
        $where = ['sp.periodo = ?'];
        $params = [$padron];

        if ($filtros['idProvincia'] !== null) {
            if ($filtros['idProvincia'] === 0) {
                $where[] = 'pv.id_provincia IS NULL';
            } else {
                $where[] = 'pv.id_provincia = ?';
                $params[] = $filtros['idProvincia'];
            }
        }

        if ($filtros['condicion'] !== null) {
            if ($filtros['condicion'] === self::CONDICION_SIN_DATO) {
                $where[] = 'p.id IS NULL';
            } else {
                $where[] = 'p.id_tipo_beneficiario = ?';
                $params[] = $filtros['condicion'];
            }
        }

        if ($filtros['parentesco'] !== null) {
            $where[] = $filtros['parentesco'] === 'titular' ? 'sp.parentesco = ?' : 'sp.parentesco <> ?';
            $params[] = self::PARENTESCO_TITULAR;
        }

        // El cruce con tb_padron solo hace falta si se filtra por condición
        $joinPadron = $filtros['condicion'] === null ? '' : "
            LEFT JOIN (
                SELECT cuil_benef, MAX(id) AS id
                FROM tb_padron
                GROUP BY cuil_benef
            ) ult ON ult.cuil_benef = sp.cuil_benef
            LEFT JOIN tb_padron p ON p.id = ult.id";

        $rows = DB::select("
            SELECT
                COALESCE(NULLIF(UPPER(TRIM(sp.localidad)), ''), '" . self::SIN_INFORMAR . "') AS localidad,
                COALESCE(UPPER(TRIM(pv.nombre)), '" . self::SIN_INFORMAR . "') AS provincia,
                SUM(sp.sexo = 'M') AS masculino,
                SUM(sp.sexo = 'F') AS femenino,
                COUNT(*) AS total
            FROM tb_super_padron sp
            LEFT JOIN tb_provincias pv ON pv.id_provincia = CAST(sp.id_prov AS UNSIGNED)
            {$joinPadron}
            WHERE " . implode(' AND ', $where) . "
            GROUP BY localidad, provincia
            ORDER BY total DESC, localidad
            " . ($limite === null ? '' : 'LIMIT ' . (int)$limite), $params);

        return $this->mapearLocalidades($rows);
    }

    private function mapearLocalidades(array $rows): array
    {
        return array_map(function ($row) {
            return [
                'localidad' => $row->localidad,
                'provincia' => $row->provincia,
                'masculino' => (int)$row->masculino,
                'femenino' => (int)$row->femenino,
                'total' => (int)$row->total,
            ];
        }, $rows);
    }

    /**
     * Afiliados del padrón Cygnus por localidad del catálogo, con la provincia de la ficha.
     * Con $limite null devuelve todas.
     */
    private function getLocalidadesCygnus(string $fechaEdad, array $filtros, ?int $limite): array
    {
        $where = [$this->whereCygnus()];
        $params = [$fechaEdad];

        if ($filtros['idProvincia'] !== null) {
            if ($filtros['idProvincia'] === 0) {
                $where[] = 'pv.id_provincia IS NULL';
            } else {
                $where[] = 'pv.id_provincia = ?';
                $params[] = $filtros['idProvincia'];
            }
        }

        if ($filtros['condicion'] !== null) {
            if ($filtros['condicion'] === self::CONDICION_SIN_DATO) {
                $where[] = 'p.id_tipo_beneficiario IS NULL';
            } else {
                $where[] = 'p.id_tipo_beneficiario = ?';
                $params[] = $filtros['condicion'];
            }
        }

        if ($filtros['parentesco'] !== null) {
            $where[] = $filtros['parentesco'] === 'titular' ? "COALESCE(p.id_parentesco, '') = ?" : "COALESCE(p.id_parentesco, '') <> ?";
            $params[] = self::PARENTESCO_TITULAR;
        }

        $rows = DB::select("
            SELECT
                COALESCE(NULLIF(UPPER(TRIM(l.nombre)), ''), '" . self::SIN_INFORMAR . "') AS localidad,
                COALESCE(UPPER(TRIM(pv.nombre)), '" . self::SIN_INFORMAR . "') AS provincia,
                SUM(p.id_sexo = 'M') AS masculino,
                SUM(p.id_sexo = 'F') AS femenino,
                COUNT(*) AS total
            " . $this->fromCygnus() . "
            LEFT JOIN tb_localidad l ON l.id_localidad = p.id_localidad
            WHERE " . implode(' AND ', $where) . "
            GROUP BY localidad, provincia
            ORDER BY total DESC, localidad
            " . ($limite === null ? '' : 'LIMIT ' . (int)$limite), $params);

        return $this->mapearLocalidades($rows);
    }

    /**
     * Filas agrupadas que cumplen los filtros, salvo los indicados en $ignorar.
     */
    private function filtrar(array $rows, array $filtros, array $ignorar = []): array
    {
        return array_filter($rows, function ($row) use ($filtros, $ignorar) {
            if (!in_array('idProvincia', $ignorar, true) && $filtros['idProvincia'] !== null
                && (int)$row->id_provincia !== $filtros['idProvincia']) {
                return false;
            }
            if (!in_array('condicion', $ignorar, true) && $filtros['condicion'] !== null && $row->condicion !== $filtros['condicion']) {
                return false;
            }
            if ($filtros['parentesco'] !== null && (bool)$row->titular !== ($filtros['parentesco'] === 'titular')) {
                return false;
            }
            return true;
        });
    }

    private function sumar(array &$acumulado, $row): void
    {
        $cantidad = (int)$row->cantidad;
        $acumulado['total'] += $cantidad;

        $sexo = $this->sexo($row);
        if ($sexo) {
            $acumulado[$sexo] += $cantidad;
        }
    }

    private function sexo($row): ?string
    {
        return $row->sexo === 'M' ? 'masculino' : ($row->sexo === 'F' ? 'femenino' : null);
    }

    /**
     * De mayor a menor cantidad, con el grupo "sin informar / sin dato" siempre al final.
     */
    private function ordenarPorTotal(array $grupos, string $clave, $claveSinDato): array
    {
        usort($grupos, function ($a, $b) use ($clave, $claveSinDato) {
            if ($a[$clave] === $claveSinDato || $b[$clave] === $claveSinDato) {
                return $a[$clave] === $claveSinDato ? 1 : -1;
            }
            return $b['total'] <=> $a['total'];
        });

        return $grupos;
    }
}
