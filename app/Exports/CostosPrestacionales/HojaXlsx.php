<?php

namespace App\Exports\CostosPrestacionales;

/**
 * Hoja de LibroXlsx: título en la fila 1, subtítulo en la 2 y la tabla desde la 4, con el
 * encabezado fijo y autofiltro.
 */
class HojaXlsx
{
    /**
     * Tipo de columna => estilo (posición en los cellXfs de LibroXlsx). El mismo en negrita está
     * 7 lugares más adelante. CUIL, DNI y códigos van como texto para que Excel no los convierta.
     */
    private const ESTILOS = ['parrafo' => 4, 'texto' => 5, 'monto' => 6, 'cantidad' => 7, 'decimal' => 8, 'porcentaje' => 9, 'fecha' => 10];
    private const NEGRITA = 7;
    private const FILA_ENCABEZADO = 4;
    private const ANCHOS = ['parrafo' => 110, 'texto' => 22, 'monto' => 18, 'cantidad' => 13, 'decimal' => 13, 'porcentaje' => 12, 'fecha' => 12];
    /** Se escribe de a bloques: una llamada a disco por fila es mucho más lenta. */
    private const BLOQUE = 262144;

    public $nombre;
    private $columnas = [];
    private $conFiltro;
    private $ruta;
    private $archivo;
    private $pendiente = '';
    private $fila = self::FILA_ENCABEZADO;

    public function __construct(string $nombre, string $subtitulo, array $columnas, bool $conFiltro)
    {
        $this->nombre = $nombre;
        $this->conFiltro = $conFiltro;
        $this->ruta = tempnam(sys_get_temp_dir(), 'hoja');
        $this->archivo = fopen($this->ruta, 'w');

        $anchos = $encabezado = '';
        foreach ($columnas as $i => $c) {
            [$id, $etiqueta, $tipo, $ancho] = $c + [2 => 'texto', 3 => null];
            $letra = self::letra($i);
            $this->columnas[] = [$id, $tipo, $letra];
            $n = $i + 1;
            $anchos .= "<col min=\"{$n}\" max=\"{$n}\" width=\"" . ($ancho ?? self::ANCHOS[$tipo]) . '" customWidth="1"/>';
            $encabezado .= $this->celda($letra . self::FILA_ENCABEZADO, $etiqueta, 3);
        }

        $primera = self::FILA_ENCABEZADO + 1;
        $this->pendiente = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0"><pane xSplit="1" ySplit="' . self::FILA_ENCABEZADO . "\" topLeftCell=\"B{$primera}\" activePane=\"bottomRight\" state=\"frozen\"/></sheetView></sheetViews>"
            . "<cols>{$anchos}</cols><sheetData>"
            . '<row r="1">' . $this->celda('A1', mb_strtoupper($nombre), 1) . '</row>'
            . '<row r="2">' . $this->celda('A2', $subtitulo, 2) . '</row>'
            . '<row r="' . self::FILA_ENCABEZADO . "\" ht=\"32\" customHeight=\"1\">{$encabezado}</row>";
    }

    /** @param array $valores [id de columna => valor]; lo que falte queda vacío */
    public function fila(array $valores, bool $negrita = false): void
    {
        $this->fila++;
        $celdas = '';
        foreach ($this->columnas as [$id, $tipo, $letra]) {
            $valor = $valores[$id] ?? null;
            if ($valor === null || $valor === '') {
                continue;
            }
            $estilo = self::ESTILOS[$tipo] + ($negrita ? self::NEGRITA : 0);
            if ($tipo === 'fecha') {
                $valor = self::serial((string) $valor);
                if ($valor === null) {
                    continue;
                }
            }
            $celdas .= $tipo === 'texto' || $tipo === 'parrafo'
                ? $this->celda($letra . $this->fila, (string) $valor, $estilo)
                : "<c r=\"{$letra}{$this->fila}\" s=\"{$estilo}\"><v>" . (is_float($valor) ? round($valor, 2) : $valor) . '</v></c>';
        }
        $this->pendiente .= "<row r=\"{$this->fila}\">{$celdas}</row>";
        if (strlen($this->pendiente) > self::BLOQUE) {
            $this->volcar();
        }
    }

    /** Termina la hoja y devuelve la ruta del XML. */
    public function cerrar(): string
    {
        $this->pendiente .= '</sheetData>';
        if ($this->conFiltro && $this->fila > self::FILA_ENCABEZADO) {
            $this->pendiente .= '<autoFilter ref="A' . self::FILA_ENCABEZADO . ':' . end($this->columnas)[2] . $this->fila . '"/>';
        }
        $this->pendiente .= '</worksheet>';
        $this->volcar();
        fclose($this->archivo);
        $this->archivo = null;

        return $this->ruta;
    }

    public function borrar(): void
    {
        if ($this->archivo) {
            fclose($this->archivo);
            $this->archivo = null;
        }
        @unlink($this->ruta);
    }

    /** XML válido: sin los caracteres de control que a veces vienen en los textos cargados a mano. */
    public static function escapar(string $texto): string
    {
        $texto = mb_check_encoding($texto, 'UTF-8') ? $texto : mb_convert_encoding($texto, 'UTF-8', 'ISO-8859-1');

        return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]|\x{FFFE}|\x{FFFF}/u', '', $texto), ENT_XML1 | ENT_COMPAT, 'UTF-8');
    }

    private function celda(string $referencia, string $texto, int $estilo): string
    {
        return "<c r=\"{$referencia}\" s=\"{$estilo}\" t=\"inlineStr\"><is><t xml:space=\"preserve\">" . self::escapar($texto) . '</t></is></c>';
    }

    private function volcar(): void
    {
        if (fwrite($this->archivo, $this->pendiente) !== strlen($this->pendiente)) {
            throw new \RuntimeException('No hay espacio en disco para generar el archivo');
        }
        $this->pendiente = '';
    }

    /** Número de serie de Excel de una fecha AAAA-MM-DD. Las anteriores a 1900 no existen en Excel. */
    private static function serial(string $fecha): ?int
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $fecha, $m) || (int) $m[1] < 1901 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return (int) (gmmktime(0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]) / 86400) + 25569;
    }

    /** 0 => A, 26 => AA */
    private static function letra(int $i): string
    {
        $letra = '';
        for ($n = $i + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letra = chr(65 + ($n - 1) % 26) . $letra;
        }

        return $letra;
    }
}
