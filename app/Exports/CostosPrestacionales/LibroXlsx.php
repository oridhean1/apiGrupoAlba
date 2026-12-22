<?php

namespace App\Exports\CostosPrestacionales;

use ZipArchive;

/**
 * Escribe un .xlsx fila por fila directo al disco (R-00000755, copia del de OSPF).
 *
 * No usa maatwebsite/excel porque arma el libro entero en memoria, y el detalle de costos tiene
 * decenas de miles de filas por mes. Las hojas se pueden ir llenando a la vez y quedan en el
 * orden en que se crearon.
 */
class LibroXlsx
{
    /** @var HojaXlsx[] */
    private $hojas = [];

    /** @param array $columnas [[id, etiqueta, tipo, ancho]], ver HojaXlsx::ESTILOS para los tipos */
    public function hoja(string $nombre, string $subtitulo, array $columnas, bool $conFiltro = true): HojaXlsx
    {
        return $this->hojas[] = new HojaXlsx($nombre, $subtitulo, $columnas, $conFiltro);
    }

    /** Cierra las hojas y devuelve la ruta del archivo. Quien lo pide es responsable de borrarlo. */
    public function guardar(): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'costos');
        $zip = new ZipArchive();
        if ($zip->open($ruta, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('No se pudo crear el archivo');
        }

        $tipos = $hojas = $relaciones = '';
        foreach ($this->hojas as $i => $hoja) {
            $n = $i + 1;
            $zip->addFile($hoja->cerrar(), "xl/worksheets/sheet{$n}.xml");
            $tipos .= "<Override PartName=\"/xl/worksheets/sheet{$n}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
            $hojas .= '<sheet name="' . HojaXlsx::escapar($hoja->nombre) . "\" sheetId=\"{$n}\" r:id=\"rId{$n}\"/>";
            $relaciones .= "<Relationship Id=\"rId{$n}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet{$n}.xml\"/>";
        }
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $zip->addFromString('[Content_Types].xml', $xml . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' . $tipos . '</Types>');
        $zip->addFromString('_rels/.rels', $xml . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', $xml . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $hojas . '</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', $xml . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $relaciones . '<Relationship Id="rIdEstilos" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        $zip->addFromString('xl/styles.xml', $xml . $this->estilos());

        $cerrado = $zip->close();
        $this->descartar();
        if (!$cerrado) {
            @unlink($ruta);
            throw new \RuntimeException('No se pudo escribir el archivo');
        }

        return $ruta;
    }

    /** Borra los temporales de las hojas. */
    public function descartar(): void
    {
        foreach ($this->hojas as $hoja) {
            $hoja->borrar();
        }
        $this->hojas = [];
    }

    /** El orden de los cellXfs es el de HojaXlsx::ESTILOS. */
    private function estilos(): string
    {
        $formatos = '<numFmts count="5">'
            . '<numFmt numFmtId="164" formatCode="&quot;$&quot; #,##0.00"/><numFmt numFmtId="165" formatCode="#,##0"/>'
            . '<numFmt numFmtId="166" formatCode="#,##0.0"/><numFmt numFmtId="167" formatCode="0.0&quot; %&quot;"/>'
            . '<numFmt numFmtId="168" formatCode="dd/mm/yyyy"/></numFmts>';
        $fuentes = '<fonts count="5"><font><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="13"/><name val="Calibri"/></font>'
            . '<font><i/><sz val="10"/><color rgb="FF6B6B66"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><name val="Calibri"/></font></fonts>';
        $fondos = '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF1E3A5F"/></patternFill></fill></fills>';

        $xfs = '<xf numFmtId="0" fontId="0" fillId="0" borderId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" applyFont="1"/>'
            . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" applyFont="1"/>'
            . '<xf numFmtId="0" fontId="3" fillId="2" borderId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>';
        foreach ([0, 4] as $fuente) {
            $xfs .= "<xf numFmtId=\"0\" fontId=\"{$fuente}\" fillId=\"0\" borderId=\"0\" applyFont=\"1\" applyAlignment=\"1\"><alignment vertical=\"top\" wrapText=\"1\"/></xf>";
            foreach ([0, 164, 165, 166, 167, 168] as $formato) {
                $xfs .= "<xf numFmtId=\"{$formato}\" fontId=\"{$fuente}\" fillId=\"0\" borderId=\"0\" applyNumberFormat=\"1\" applyFont=\"1\"/>";
            }
        }

        return '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' . $formatos . $fuentes . $fondos
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="18">' . str_replace('<xf ', '<xf xfId="0" ', $xfs) . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }
}
