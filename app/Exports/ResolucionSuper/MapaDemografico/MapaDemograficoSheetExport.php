<?php

namespace App\Exports\ResolucionSuper\MapaDemografico;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomStartCell;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Hoja del mapa demográfico: título en la fila 1, padrón y filtros en la fila 2 y la
 * tabla desde la fila 4, con la última fila de totales. Las columnas numéricas son las
 * que siguen a las $columnasTexto primeras; los ceros se escriben (no quedan celdas vacías).
 */
class MapaDemograficoSheetExport implements FromArray, WithTitle, WithStyles, ShouldAutoSize, WithCustomStartCell, WithStrictNullComparison
{
    public const FILA_ENCABEZADO = 4;

    private $nombreHoja;
    private $titulo;
    private $subtitulo;
    private $encabezados;
    private $filas;
    private $columnasTexto;

    public function __construct(string $nombreHoja, string $titulo, string $subtitulo, array $encabezados, array $filas, int $columnasTexto = 1)
    {
        $this->nombreHoja = $nombreHoja;
        $this->titulo = $titulo;
        $this->subtitulo = $subtitulo;
        $this->encabezados = $encabezados;
        $this->filas = $filas;
        $this->columnasTexto = $columnasTexto;
    }

    public function title(): string
    {
        return $this->nombreHoja;
    }

    public function startCell(): string
    {
        return 'A' . self::FILA_ENCABEZADO;
    }

    public function array(): array
    {
        return array_merge([$this->encabezados], $this->filas);
    }

    public function styles(Worksheet $sheet)
    {
        $ultimaColumna = chr(ord('A') + count($this->encabezados) - 1);
        $primeraNumerica = chr(ord('A') + $this->columnasTexto);
        $ultimaFila = self::FILA_ENCABEZADO + count($this->filas);

        $sheet->mergeCells("A1:{$ultimaColumna}1");
        $sheet->setCellValue('A1', $this->titulo);
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 13],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);

        $sheet->mergeCells("A2:{$ultimaColumna}2");
        $sheet->setCellValue('A2', $this->subtitulo);
        $sheet->getStyle('A2')->applyFromArray([
            'font' => ['italic' => true, 'size' => 10, 'color' => ['rgb' => '475569']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);

        $encabezado = 'A' . self::FILA_ENCABEZADO . ":{$ultimaColumna}" . self::FILA_ENCABEZADO;
        $sheet->getStyle($encabezado)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '3C91E6']],
        ]);

        $sheet->getStyle('A' . self::FILA_ENCABEZADO . ":{$ultimaColumna}{$ultimaFila}")->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);

        $sheet->getStyle("A{$ultimaFila}:{$ultimaColumna}{$ultimaFila}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EBF5FF']],
        ]);

        $sheet->getStyle($primeraNumerica . (self::FILA_ENCABEZADO + 1) . ":{$ultimaColumna}{$ultimaFila}")
            ->getNumberFormat()->setFormatCode('#,##0');

        return [];
    }
}
