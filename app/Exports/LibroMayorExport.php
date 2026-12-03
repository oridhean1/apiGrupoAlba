<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/**
 * Libro Mayor en Excel (R-00000722 p.7). Misma estructura que el PDF (reportes.pdflibromayor):
 * por cuenta, saldo anterior, movimientos con saldo acumulado y total; al pie, el total general.
 * Recibe el array de LibroMayorRepository::findByReporteLibroMayor().
 */
class LibroMayorExport implements FromArray, WithHeadings, ShouldAutoSize, WithStyles, WithColumnFormatting
{
    private array $filasNegrita = [];

    public function __construct(private array $reporte)
    {
    }

    public function headings(): array
    {
        return ['CUENTA', 'FECHA', 'N° ASIENTO', 'MODELO', 'LEYENDA', 'OBSERVACIONES', 'DEBE', 'HABER', 'SALDO'];
    }

    public function array(): array
    {
        $filas = [];
        $fila = 1; // la 1 es el encabezado

        foreach ($this->reporte['cuentas'] ?? [] as $cuenta) {
            $nombre = ($cuenta['codigo_cuenta'] ?? '') . ' - ' . ($cuenta['nombre_cuenta'] ?? '');
            $saldoAnt = $cuenta['saldo_anterior'] ?? 0;
            $running = (float) (is_array($saldoAnt) ? ($saldoAnt['saldo_anterior'] ?? 0) : $saldoAnt);

            $filas[] = [$nombre, '', '', '', 'SALDO ANTERIOR', '', null, null, $running];
            $this->filasNegrita[] = ++$fila;

            foreach ($cuenta['movimientos'] ?? [] as $mov) {
                $debe = (float) ($mov['debe'] ?? $mov['monto_debe'] ?? 0);
                $haber = (float) ($mov['haber'] ?? $mov['monto_haber'] ?? 0);
                $running += $debe - $haber;
                $filas[] = [
                    $nombre,
                    $mov['fecha'] ?? $mov['fecha_asiento'] ?? '',
                    $mov['numero'] ?? '',
                    $mov['modelo'] ?? $mov['asiento_modelo'] ?? '',
                    $mov['leyenda'] ?? $mov['asiento_leyenda'] ?? '',
                    $mov['observaciones'] ?? '',
                    $debe,
                    $haber,
                    $running,
                ];
                $fila++;
            }

            $filas[] = [$nombre, '', '', '', 'TOTAL CUENTA', '', (float) ($cuenta['total_debe'] ?? 0),
                (float) ($cuenta['total_haber'] ?? 0), (float) ($cuenta['saldo_final'] ?? $running)];
            $this->filasNegrita[] = ++$fila;
        }

        $tot = $this->reporte['totales'] ?? [];
        $filas[] = ['TOTAL GENERAL', '', '', '', '', '', (float) ($tot['total_debe'] ?? 0), (float) ($tot['total_haber'] ?? 0), null];
        $this->filasNegrita[] = ++$fila;

        return $filas;
    }

    public function columnFormats(): array
    {
        return [
            'G' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
            'H' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
            'I' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
        ];
    }

    public function styles($sheet)
    {
        $estilos = [1 => ['font' => ['bold' => true]]];
        foreach ($this->filasNegrita as $f) {
            $estilos[$f] = ['font' => ['bold' => true]];
        }
        return $estilos;
    }
}
