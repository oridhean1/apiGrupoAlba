<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/**
 * Libro Diario en Excel: una fila por línea de asiento, con total al pie (R-00000722 p.6).
 * Las filas las arma LibroDiarioController::getExportLibroDiarioExcel().
 */
class LibroDiarioExport implements FromCollection, WithHeadings, ShouldAutoSize, WithStyles, WithColumnFormatting
{
    public function __construct(private Collection $rows)
    {
    }

    public function collection()
    {
        $filas = $this->rows->map(fn ($r) => array_values($r));

        return $filas->push(['', '', '', '', 'TOTAL', $this->rows->sum('dDebe'), $this->rows->sum('dHaber'), '']);
    }

    public function headings(): array
    {
        return ['PERÍODO', 'FECHA', 'N° ASIENTO', 'LEYENDA', 'CUENTA', 'DEBE', 'HABER', 'RECURSO'];
    }

    public function columnFormats(): array
    {
        return [
            'F' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
            'G' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
        ];
    }

    public function styles($sheet)
    {
        $ultima = $this->rows->count() + 2;

        return [
            1 => ['font' => ['bold' => true]],
            $ultima => ['font' => ['bold' => true]],
        ];
    }
}
