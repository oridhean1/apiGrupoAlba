<?php

namespace App\Exports\ResolucionSuper;

use App\Exports\ResolucionSuper\MapaDemografico\MapaDemograficoSheetExport;
use App\Http\Controllers\SuperIntendencia\Repository\MapaDemograficoRepository;
use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Libro Excel del mapa demográfico (R-00000765): pirámide por sexo y grupo etario, provincias,
 * condición de afiliación y todas las localidades del padrón con los filtros aplicados.
 */
class MapaDemograficoExport implements WithMultipleSheets
{
    protected $datos;

    public function __construct(array $datos)
    {
        $this->datos = $datos;
    }

    public function sheets(): array
    {
        $subtitulo = $this->subtitulo();
        $sexo = ['Masculino', 'Femenino', 'Total'];

        return [
            new MapaDemograficoSheetExport(
                'Grupo etario',
                'MAPA DEMOGRAFICO - POBLACION POR SEXO Y GRUPO ETARIO',
                $subtitulo,
                array_merge(['Grupo etario'], $sexo),
                $this->filas($this->datos['piramide'], ['grupo'])
            ),
            new MapaDemograficoSheetExport(
                'Provincias',
                'MAPA DEMOGRAFICO - POBLACION POR PROVINCIA',
                $subtitulo,
                array_merge(['Provincia'], $sexo),
                $this->filas($this->datos['provincias'], ['provincia'])
            ),
            new MapaDemograficoSheetExport(
                'Condición',
                'MAPA DEMOGRAFICO - POBLACION POR CONDICION DE AFILIACION',
                $subtitulo,
                array_merge(['Condición de afiliación'], $sexo),
                $this->filas($this->datos['condiciones'], ['nombre'])
            ),
            new MapaDemograficoSheetExport(
                'Localidades',
                'MAPA DEMOGRAFICO - POBLACION POR LOCALIDAD',
                $subtitulo,
                array_merge(['Localidad', 'Provincia'], $sexo),
                $this->filas($this->datos['localidades'], ['localidad', 'provincia']),
                2
            ),
        ];
    }

    /**
     * Filas de la tabla más la fila de totales (suma de las columnas numéricas).
     */
    private function filas(array $grupos, array $columnasTexto, array $columnasNumericas = ['masculino', 'femenino', 'total']): array
    {
        $filas = [];
        $suma = array_fill_keys($columnasNumericas, 0);

        foreach ($grupos as $grupo) {
            $fila = [];
            foreach ($columnasTexto as $columna) {
                $fila[] = $grupo[$columna];
            }
            foreach ($columnasNumericas as $columna) {
                $fila[] = $grupo[$columna];
                $suma[$columna] += $grupo[$columna];
            }
            $filas[] = $fila;
        }

        $filaTotal = array_fill(0, count($columnasTexto), '');
        $filaTotal[0] = 'TOTALES';
        $filas[] = array_merge($filaTotal, array_values($suma));

        return $filas;
    }

    private function subtitulo(): string
    {
        $periodo = $this->datos['periodo'];
        $filtros = $this->datos['filtros'];
        $partes = [
            $periodo['poblacion'],
            'Edad al ' . Carbon::parse($periodo['fechaEdad'])->format('d/m/Y'),
        ];

        if ($filtros['idProvincia'] !== null) {
            $partes[] = 'Provincia: ' . $this->nombre($this->datos['provincias'], 'idProvincia', $filtros['idProvincia'], 'provincia');
        }
        if ($filtros['condicion'] !== null) {
            $partes[] = 'Condición: ' . $this->nombre($this->datos['condiciones'], 'condicion', $filtros['condicion'], 'nombre');
        }
        if ($filtros['parentesco'] !== null) {
            $partes[] = $filtros['parentesco'] === 'titular' ? 'Solo titulares' : 'Solo familiares';
        }

        return implode(' · ', $partes);
    }

    private function nombre(array $grupos, string $clave, $valor, string $campo): string
    {
        foreach ($grupos as $grupo) {
            if ($grupo[$clave] === $valor) {
                return $grupo[$campo];
            }
        }

        return MapaDemograficoRepository::SIN_INFORMAR;
    }
}
