<?php

namespace App\Http\Controllers\Contabilidad\Services;

use App\Http\Controllers\Contabilidad\Repository\LibroMayorRepository;
use App\Http\Controllers\Contabilidad\Repository\PeriodosContablesRepository;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\View;

class LibroMayorController extends Controller
{

    private $libroMayorRepository;
    private $periodoContableRepositorio;

    public function __construct(
        LibroMayorRepository $libroMayorRepository,
        PeriodosContablesRepository $periodoContableRepositorio
    ) {
        $this->libroMayorRepository = $libroMayorRepository;
        $this->periodoContableRepositorio = $periodoContableRepositorio;
    }

    /**
     * Generar el libro mayor con los filtros especificados
     */
    public function getLibroMayor(Request $request)
    {
        try {
            // Validar que se especifique al menos un criterio de filtro temporal
            if (is_null($request->id_periodo_contable) && (is_null($request->desde) || is_null($request->hasta))) {
                return response()->json([
                    'message' => 'Debe especificar un período contable o un rango de fechas para generar el libro mayor.'
                ], 422);
            }

            // Si viene período contable, obtener sus fechas para el cálculo del saldo anterior
            if (!is_null($request->id_periodo_contable)) {
                $periodo = $this->periodoContableRepositorio->findById($request->id_periodo_contable);

                if ($periodo) {
                    // Mantener el período para los movimientos, pero establecer fechas para saldo anterior
                    if ($periodo->id_tipo_periodo === 1) {
                        // Período mensual: usar fechas del mes
                        $request->merge([
                            'fecha_inicio_periodo' => $periodo->periodo_inicio,
                            'fecha_fin_periodo' => $periodo->periodo_fin
                        ]);
                    } elseif ($periodo->id_tipo_periodo === 2) {
                        // Período anual: usar fechas del año
                        $request->merge([
                            'fecha_inicio_periodo' => $periodo->anio_periodo . '-01-01',
                            'fecha_fin_periodo' => $periodo->anio_periodo . '-12-31'
                        ]);
                    }
                }
            }

            // Generar el libro mayor agrupado por cuenta
            $libroMayor = $this->libroMayorRepository->findByResumenPorCuenta($request);

            // Devolver el array directamente (el frontend espera un array de cuentas con movimientos)
            return response()->json($libroMayor, 200);

        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error al generar el libro mayor: ' . $e->getMessage()
            ], 500);
        }
    }


    /**
     * Generar el reporte del libro mayor listo para PDF
     */
    public function getReporteLibroMayor(Request $request)
    {
        try {
            $error = $this->prepararFiltrosReporte($request);
            if ($error) {
                return $error;
            }

            // Generar reporte (puedes pasar info de empresa si la tienes)
            $reporte = $this->libroMayorRepository->findByReporteLibroMayor($request);

            // Renderizar la vista Blade a HTML
            $html = View::make('reportes.pdflibromayor', compact('reporte'))->render();

            // Configurar mPDF y generar PDF
            $mpdf = new \Mpdf\Mpdf([
                'default_font' => 'quicksand',
                'format' => 'A4',
                'margin_top' => 5,
                'margin_bottom' => 5,
                'margin_left' => 6,
                'margin_right' => 6
            ]);

            $mpdf->fontdata['quicksand'] = [
                'R' => 'resources/fonts/Quicksand-Regular.ttf',
                'B' => 'resources/fonts/Quicksand-Bold.ttf',
                'I' => 'resources/fonts/Quicksand-Light.ttf',
                'BI' => 'resources/fonts/Quicksand-SemiBold.ttf'
            ];

            $mpdf->showWatermarkText = false;
            $mpdf->WriteHTML($html);

            $pdfOutput = $mpdf->Output('libro-mayor.pdf', 'S');

            return response($pdfOutput, 200)
                ->header('Content-Type', 'application/pdf')
                ->header('Content-Disposition', 'attachment; filename="libro-mayor.pdf"');
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error al generar el reporte libro mayor: ' . $e->getMessage()
            ], 500);
        }
    }

    /** Valida los filtros y completa las fechas del período (lo comparten el PDF y el Excel). */
    private function prepararFiltrosReporte(Request $request)
    {
        // Validar que se especifique al menos un criterio de filtro temporal
        if (is_null($request->id_periodo_contable) && (is_null($request->desde) || is_null($request->hasta))) {
            return response()->json([
                'message' => 'Debe especificar un período contable o un rango de fechas para generar el libro mayor.'
            ], 422);
        }

        // Si viene período contable, obtener sus fechas para el cálculo del saldo anterior
        if (!is_null($request->id_periodo_contable)) {
            $periodo = $this->periodoContableRepositorio->findById($request->id_periodo_contable);

            if ($periodo) {
                // Mantener el período para los movimientos, pero establecer fechas para saldo anterior
                if ($periodo->id_tipo_periodo === 1) {
                    // Período mensual: usar fechas del mes
                    $request->merge([
                        'fecha_inicio_periodo' => $periodo->periodo_inicio,
                        'fecha_fin_periodo' => $periodo->periodo_fin
                    ]);
                } elseif ($periodo->id_tipo_periodo === 2) {
                    // Período anual: usar fechas del año
                    $request->merge([
                        'fecha_inicio_periodo' => $periodo->anio_periodo . '-01-01',
                        'fecha_fin_periodo' => $periodo->anio_periodo . '-12-31'
                    ]);
                }
            }
        }

        return null;
    }

    /** Libro Mayor en Excel, mismo contenido que el PDF (R-00000722 p.7). */
    public function getExportarLibroMayorExcel(Request $request)
    {
        try {
            $error = $this->prepararFiltrosReporte($request);
            if ($error) {
                return $error;
            }

            $reporte = $this->libroMayorRepository->findByReporteLibroMayor($request);

            return \Maatwebsite\Excel\Facades\Excel::download(new \App\Exports\LibroMayorExport($reporte), 'libro-mayor.xlsx');
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error al exportar el libro mayor: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Calcular totales generales del libro mayor
     */
    private function calcularTotalesGenerales($libroMayor)
    {
        $totalDebe = 0;
        $totalHaber = 0;
        $totalSaldoAnterior = 0;

        foreach ($libroMayor as $cuenta) {
            $totalDebe += $cuenta['total_debe'];
            $totalHaber += $cuenta['total_haber'];
            if (isset($cuenta['saldo_anterior'])) {
                $totalSaldoAnterior += $cuenta['saldo_anterior']['saldo_anterior'];
            }
        }

        return [
            'total_debe' => $totalDebe,
            'total_haber' => $totalHaber,
            'total_saldo_anterior' => $totalSaldoAnterior,
            'diferencia' => $totalDebe - $totalHaber,
            'cantidad_cuentas' => count($libroMayor)
        ];
    }
}
