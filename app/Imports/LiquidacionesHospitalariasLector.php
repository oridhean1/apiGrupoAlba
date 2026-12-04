<?php

namespace App\Imports;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Lee el Excel "Débitos Modelo Exportación" de Liquidaciones Hospitalarias (R-00000368).
 *
 * Reglas confirmadas por el cliente (02/11/2026):
 * - Se importan solo las hojas REGIMEN GENERAL ALBA, REGIMEN GENERAL BENE y MONOTRIBUTO (la hoja P0001098 viene vacía).
 * - La última fila de cada hoja trae solo el total de IMP_GASTO: no es una prestación.
 * - Tipo de régimen sale de la columna Origen (Régimen General / Monotributo).
 *
 * No guarda nada: devuelve las filas listas para insertar, o los errores encontrados.
 */
class LiquidacionesHospitalariasLector
{
    public const HOJAS = ['REGIMEN GENERAL ALBA', 'REGIMEN GENERAL BENE', 'MONOTRIBUTO'];

    public const COLUMNAS = [
        'NRO_PEDIDO', 'COMP_GASTO', 'PRES_GASTO', 'AFIL_GASTO', 'NRO_CUIL', 'TIPODOC', 'NRODOC', 'IMP_GASTO',
        'PRACTICA', 'CANTIDAD', 'MES_PRESTA', 'CMP_OSMITA', 'CMP_FECHA', 'FECHINIAPO', 'ORIGEN',
    ];

    /** @var array<int, array> filas listas para insertar (sin usuario ni fecha de importación) */
    public array $filas = [];
    /** @var array<string, array{cantidad:int, importe:float}> resumen por hoja */
    public array $resumenHojas = [];
    /** @var string[] */
    public array $errores = [];

    public function leer(string $ruta): void
    {
        $reader = IOFactory::createReaderForFile($ruta);
        $reader->setReadDataOnly(true);
        $libro = $reader->load($ruta);

        foreach ($libro->getAllSheets() as $hoja) {
            $nombreHoja = $this->normalizar($hoja->getTitle());
            if (!in_array($nombreHoja, self::HOJAS, true)) {
                continue;
            }
            $this->leerHoja($nombreHoja, $hoja->toArray(null, true, false, false));
        }

        if (empty($this->resumenHojas) && empty($this->errores)) {
            $this->errores[] = 'El archivo no tiene ninguna de las hojas esperadas: ' . implode(', ', self::HOJAS) . '.';
        } elseif (empty($this->filas) && empty($this->errores)) {
            $this->errores[] = 'El archivo no tiene prestaciones para importar.';
        }
    }

    private function leerHoja(string $nombreHoja, array $rows): void
    {
        $this->resumenHojas[$nombreHoja] = ['cantidad' => 0, 'importe' => 0.0];
        if (empty($rows)) {
            return;
        }

        // Ubica cada columna por su encabezado (fila 1), así no depende del orden.
        $indice = [];
        foreach ($rows[0] as $i => $titulo) {
            $indice[$this->normalizar((string) $titulo)] = $i;
        }
        $faltantes = array_diff(self::COLUMNAS, array_keys($indice));
        if (!empty($faltantes)) {
            $this->errores[] = "Hoja {$nombreHoja}: faltan las columnas " . implode(', ', $faltantes) . '.';
            return;
        }

        foreach (array_slice($rows, 1, null, true) as $i => $row) {
            $nroFila = $i + 1;
            $v = fn (string $col) => $row[$indice[$col]] ?? null;

            $nroPedido = $this->texto($v('NRO_PEDIDO'));
            if ($nroPedido === null) {
                // Fila vacía o fila de total (solo trae IMP_GASTO): no es una prestación.
                if ($this->texto($v('COMP_GASTO')) !== null || $this->texto($v('AFIL_GASTO')) !== null || $this->texto($v('PRACTICA')) !== null) {
                    $this->errores[] = "Hoja {$nombreHoja}, fila {$nroFila}: falta NRO_PEDIDO.";
                }
                continue;
            }
            if (!ctype_digit($nroPedido)) {
                $this->errores[] = "Hoja {$nombreHoja}, fila {$nroFila}: NRO_PEDIDO no es un número ({$nroPedido}).";
                continue;
            }

            $importe = $this->numero($v('IMP_GASTO'));
            if ($importe === null) {
                $this->errores[] = "Hoja {$nombreHoja}, fila {$nroFila}: IMP_GASTO no es un importe válido.";
                continue;
            }

            $cmpFecha = $this->fecha($v('CMP_FECHA'));
            $mesPresta = $this->texto($v('MES_PRESTA'));
            $origen = $this->texto($v('ORIGEN'));

            $this->filas[] = [
                'nro_pedido' => (int) $nroPedido,
                'hoja' => $nombreHoja,
                'comp_gasto' => $this->texto($v('COMP_GASTO')),
                'pres_gasto' => $this->texto($v('PRES_GASTO')),
                'afil_gasto' => $this->texto($v('AFIL_GASTO')),
                'nro_cuil' => $this->texto($v('NRO_CUIL')),
                'tipodoc' => $this->texto($v('TIPODOC')),
                'nrodoc' => $this->texto($v('NRODOC')),
                'imp_gasto' => round($importe, 2),
                'practica' => $this->texto($v('PRACTICA')),
                'cantidad' => $this->numero($v('CANTIDAD')),
                'mes_presta' => $mesPresta,
                'periodo_prestacion' => $this->periodoDeMesPresta($v('MES_PRESTA')),
                'cmp_osmita' => $this->texto($v('CMP_OSMITA')),
                'cmp_fecha' => $cmpFecha,
                // Pendiente de confirmar con el cliente: por ahora el período de liquidación es el mes de CMP_FECHA.
                'periodo_liquidacion' => $cmpFecha ? substr($cmpFecha, 0, 7) : null,
                'fechiniapo' => $this->texto($v('FECHINIAPO')),
                'origen' => $origen,
                'tipo_regimen' => $this->tipoRegimen($origen, $nombreHoja),
            ];

            $this->resumenHojas[$nombreHoja]['cantidad']++;
            $this->resumenHojas[$nombreHoja]['importe'] += $importe;
        }
    }

    private function tipoRegimen(?string $origen, string $nombreHoja): string
    {
        $base = $origen ? $this->normalizar($origen) : $nombreHoja;
        return str_contains($base, 'MONOTRIBUTO') ? 'MONOTRIBUTO' : 'REGIMEN GENERAL';
    }

    /** MES_PRESTA viene como "MM/AAAA"; si Excel lo guardó como fecha, viene como número de serie. */
    private function periodoDeMesPresta($valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        if (is_numeric($valor) && (float) $valor > 1000) {
            return ExcelDate::excelToDateTimeObject((float) $valor)->format('Y-m');
        }
        if (preg_match('/^(\d{1,2})\s*[\/\-]\s*(\d{4})$/', trim((string) $valor), $m)) {
            return sprintf('%04d-%02d', $m[2], $m[1]);
        }
        return null;
    }

    /** CMP_FECHA viene como número de serie de Excel (ej. 46100) o como texto dd/mm/aaaa. Devuelve Y-m-d. */
    private function fecha($valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        if (is_numeric($valor)) {
            return ExcelDate::excelToDateTimeObject((float) $valor)->format('Y-m-d');
        }
        $texto = trim((string) $valor);
        foreach (['d/m/Y', 'Y-m-d', 'd-m-Y'] as $formato) {
            $fecha = \DateTime::createFromFormat('!' . $formato, $texto);
            if ($fecha && $fecha->format($formato) === $texto) {
                return $fecha->format('Y-m-d');
            }
        }
        return null;
    }

    private function numero($valor): ?float
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        if (is_numeric($valor)) {
            return (float) $valor;
        }
        // Texto con formato argentino: "$ 1.234,56"
        $limpio = str_replace(['$', ' ', '.'], '', (string) $valor);
        $limpio = str_replace(',', '.', $limpio);
        return is_numeric($limpio) ? (float) $limpio : null;
    }

    /** Texto recortado; los números enteros (CUIL, DNI, pedido) sin decimales ni notación científica. */
    private function texto($valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        if (is_float($valor) && floor($valor) == $valor) {
            $valor = sprintf('%.0f', $valor);
        }
        $texto = trim((string) $valor);
        return $texto === '' ? null : $texto;
    }

    private function normalizar(string $texto): string
    {
        return strtoupper(preg_replace('/\s+/', ' ', trim($texto)));
    }
}
