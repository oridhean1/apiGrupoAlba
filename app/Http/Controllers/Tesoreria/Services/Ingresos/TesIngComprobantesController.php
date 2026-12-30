<?php

namespace App\Http\Controllers\Tesoreria\Services\Ingresos;

use App\Http\Controllers\Tesoreria\Repository\Ingresos\TesIngComprobanteRepository;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;

/**
 * Circuito de ingresos — importación de comprobantes de venta de ARCA.
 *
 * Las dos rutas reciben el mismo archivo: `previsualizar` no graba nada; `confirmar` lo vuelve a
 * leer y valida de nuevo antes de grabar (no se confía en el resultado de la vista previa).
 * `asociaciones`: JSON {fila: ref | [{ref, importe}, ...]} con las facturas de cada NC/ND, donde
 * ref = id_comprobante | "fila:N".
 */
class TesIngComprobantesController extends Controller
{
    public function postPrevisualizar(Request $request, TesIngComprobanteRepository $repo)
    {
        $request->validate([
            'archivo' => 'required|file|mimes:xlsx,xls,csv,txt',
            'id_razon' => 'required|integer',
        ]);

        try {
            return response()->json($repo->previsualizar(
                $request->file('archivo')->getRealPath(),
                $request->input('id_razon'),
                $this->asociaciones($request)
            ));
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function postConfirmar(Request $request, TesIngComprobanteRepository $repo)
    {
        $request->validate([
            'archivo' => 'required|file|mimes:xlsx,xls,csv,txt',
            'id_razon' => 'required|integer',
        ]);

        try {
            $r = $repo->confirmar(
                $request->file('archivo')->getRealPath(),
                $request->file('archivo')->getClientOriginalName(),
                $request->input('id_razon'),
                $this->asociaciones($request)
            );

            return response()->json([
                'message' => "Se importaron {$r['importados']} comprobantes" . ($r['observados'] ? " ({$r['observados']} observados no se grabaron)" : ''),
                'data' => $r,
            ], 201);
        } catch (QueryException $e) {
            Log::error('Error importar comprobantes de venta: ' . $e->getMessage());
            return response()->json(['message' => 'Error al importar los comprobantes'], 500);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    /** Usa el saldo a favor de una NC para cancelar otra factura del mismo cliente (sin asiento). */
    public function postAplicarSaldoNc(Request $request, TesIngComprobanteRepository $repo)
    {
        $request->validate([
            'id_comprobante_nc' => 'required|integer',
            'id_comprobante' => 'required|integer',
            'importe' => 'required|numeric|gt:0',
        ]);

        try {
            $i = $repo->aplicarSaldoNotaCredito($request->input('id_comprobante_nc'), $request->input('id_comprobante'), $request->input('importe'));
            return response()->json(['message' => 'Saldo a favor aplicado', 'data' => $i], 201);
        } catch (QueryException $e) {
            Log::error('Error aplicar saldo de NC: ' . $e->getMessage());
            return response()->json(['message' => 'Error al aplicar el saldo a favor'], 500);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    public function deleteAplicacionSaldoNc($idImputacion, TesIngComprobanteRepository $repo)
    {
        try {
            $repo->desaplicarSaldoNotaCredito($idImputacion);
            return response()->json(['message' => 'Aplicación deshecha']);
        } catch (QueryException $e) {
            Log::error('Error desaplicar saldo de NC: ' . $e->getMessage());
            return response()->json(['message' => 'Error al deshacer la aplicación'], 500);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    /**
     * R-00000737: quita una NC de la factura a la que está aplicada o, con `id_comprobante`, la
     * reasigna a esa factura.
     */
    public function postCorregirAplicacionNc($idImputacion, Request $request, TesIngComprobanteRepository $repo)
    {
        $request->validate(['id_comprobante' => 'nullable|integer']);

        try {
            $r = $repo->corregirAplicacionNotaCredito($idImputacion, $request->input('id_comprobante'));
            $plata = fn($n) => '$ ' . number_format($n, 2, ',', '.');
            $message = !$request->input('id_comprobante')
                ? "Se quitó la nota de crédito de la factura: {$plata($r['a_favor'])} quedan como saldo a favor del cliente."
                : ($r['a_favor'] > 0
                    ? "Nota de crédito reasignada: se aplicaron {$plata($r['aplicado'])} y {$plata($r['a_favor'])} quedan como saldo a favor del cliente."
                    : 'Nota de crédito reasignada.');
            return response()->json(['message' => $message, 'data' => $r]);
        } catch (QueryException $e) {
            Log::error('Error corregir aplicación de NC: ' . $e->getMessage());
            return response()->json(['message' => 'Error al corregir la aplicación de la nota de crédito'], 500);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    /**
     * R-00000770: quita la factura a la que corresponde una ND o, con `id_comprobante`, la cambia por
     * esa. No mueve saldos.
     */
    public function postCorregirFacturaNd($idNd, $idFactura, Request $request, TesIngComprobanteRepository $repo)
    {
        $request->validate(['id_comprobante' => 'nullable|integer']);

        try {
            $repo->corregirFacturaNotaDebito($idNd, $idFactura, $request->input('id_comprobante'));
            return response()->json(['message' => $request->input('id_comprobante')
                ? 'Nota de débito reasignada.'
                : 'Se quitó la factura asociada a la nota de débito.']);
        } catch (QueryException $e) {
            Log::error('Error corregir factura de ND: ' . $e->getMessage());
            return response()->json(['message' => 'Error al corregir la factura de la nota de débito'], 500);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    private function asociaciones(Request $request): array
    {
        $a = $request->input('asociaciones', []);
        return is_string($a) ? (json_decode($a, true) ?: []) : (array) $a;
    }
}
