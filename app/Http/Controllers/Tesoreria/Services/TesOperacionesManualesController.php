<?php

namespace App\Http\Controllers\Tesoreria\Services;

use App\Http\Controllers\facturacion\repository\FacturaRepository;
use App\Http\Controllers\Tesoreria\Repository\TesCuentasBancariasRepository;
use App\Http\Controllers\Tesoreria\Repository\TesOperacionesManuelesRepository;
use App\Http\Controllers\Tesoreria\Repository\TesRegistroExtractoRepository;
use App\Models\Tesoreria\TesCuentasBancariasEntity;
use App\Http\Controllers\Utils\ManejadorDeArchivosUtils;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class TesOperacionesManualesController extends Controller
{

    public function getNuevaOperacion(
        Request $request,
        TesOperacionesManuelesRepository $operacion,
        TesCuentasBancariasRepository $cuenta,
        ManejadorDeArchivosUtils $storage,
        FacturaRepository $repoFactus,
        TesRegistroExtractoRepository $registro
    ) {
        try {
            DB::beginTransaction();
            $params = json_decode($request->data);

            // R-00000722 p.14: la operación genera su asiento. Antes se valida la razón social de la
            // cuenta contra la elegida en pantalla, y la fecha (el movimiento y el asiento la usan).
            $origen = TesCuentasBancariasEntity::find($params->id_cuenta_bancaria ?? null);
            if (!$origen || empty($origen->id_razon)) {
                DB::rollBack();
                return response()->json(['message' => 'La cuenta bancaria de origen no tiene razón social asignada: no se puede registrar la operación.'], 409);
            }
            if (empty($params->id_razon) || (int) $params->id_razon !== (int) $origen->id_razon) {
                DB::rollBack();
                return response()->json(['message' => 'La cuenta bancaria de origen no es de la razón social elegida.'], 409);
            }
            $fechaOp = !empty($params->fecha_operacion) ? Carbon::parse($params->fecha_operacion)->toDateString() : null;
            if (!$fechaOp) {
                DB::rollBack();
                return response()->json(['message' => 'La operación no tiene fecha.'], 409);
            }
            if ($fechaOp > Carbon::now('America/Argentina/Buenos_Aires')->toDateString()) {
                DB::rollBack();
                return response()->json(['message' => 'La fecha de la operación no puede ser futura.'], 409);
            }
            if (!is_numeric($params->monto_operacion ?? null) || (float) $params->monto_operacion <= 0) {
                DB::rollBack();
                return response()->json(['message' => 'El monto de la operación tiene que ser mayor a cero.'], 409);
            }
            $concepto = $params->concepto_bancario ?? null;

            //@ VARIFICAR EL ESTADO DE LA CUENTA ORIGEN
            if (!$cuenta->findByVerificarEstadoCuenta($params->id_cuenta_bancaria, '1')) {
                DB::rollBack();
                return response()->json(['message' => 'No hemos podido procesar tu operación porque la cuenta bancaria de origen se encuentra temporalmente <b>Bloqueada</b>. Por favor, revisa la cuenta e inténtalo otra vez.'], 409);
            }

            // @ [RETIRO] VERIFICAMOS SI TENEMOS UN FONDOS EN LA CUENTA DE PAGO
            if (
                !$cuenta->findByVerificarSaldoCuenta($params->id_cuenta_bancaria, $params->monto_operacion)
                && ($params->id_tipo_transaccion == '2' || $params->id_tipo_transaccion == '3')
            ) {
                DB::rollBack();
                return response()->json(['message' => 'No hemos podido procesar tu operación porque la cuenta bancaria seleccionada no tiene fondos suficientes. Por favor, revisa tu saldo e inténtalo otra vez.'], 409);
            }

            // @SUBIR ARCHIVO
            $archivo = $storage->findBycargarArchivo("COMP_PAG_" . $params->id_tipo_transaccion . $params->id_cuenta_bancaria, 'tesoreria/operaciones_manuales', $request);

            //@REGISTRAR LA OPERACION MANUAL
            $opDb = $operacion->findByNuevaOperacion($params, $archivo);

            //@CONFIRMAMOS LA FACTURA
            if (is_numeric($params->id_factura)) {
                $repoFactus->findByUpdateEstado($params->id_factura, 1);
            }

            // @AFECTAMOS LA CUENTA BANCARIA
            // @TIPO [1] = INGRESO
            if ($params->id_tipo_transaccion == '1') {
                $cuenta->findByDepositoCuenta($params->id_cuenta_bancaria, $params->monto_operacion);
                $cuenta->findByRegistrarMovimiento($params->id_cuenta_bancaria, $params->monto_operacion, 'INGRESO', null, $opDb->id_operacion, 'OPER. MANUAL', $fechaOp);
                $registro->asientoOperacionManual($opDb->id_operacion, $params->id_cuenta_bancaria, 'INGRESO', (float) $params->monto_operacion, $fechaOp, $concepto, null, $params->observaciones ?? null);
            } else if ($params->id_tipo_transaccion == '2') {
                // @TIPO [2] = RETIRO
                $cuenta->findByRetiroCuenta($params->id_cuenta_bancaria, $params->monto_operacion);
                $cuenta->findByRegistrarMovimiento($params->id_cuenta_bancaria, $params->monto_operacion, 'EGRESO', null, $opDb->id_operacion, 'OPER. MANUAL', $fechaOp);
                $registro->asientoOperacionManual($opDb->id_operacion, $params->id_cuenta_bancaria, 'EGRESO', (float) $params->monto_operacion, $fechaOp, $concepto, null, $params->observaciones ?? null);
            } else if ($params->id_tipo_transaccion == '3') {
                // @TIPO [2] = TRANSFERENCIA

                //@VERIFICAR EL ESTADO DE CUENTA DESTINO
                if (!$cuenta->findByVerificarEstadoCuenta($params->id_cuenta_bancaria_destino, '1')) {
                    DB::rollBack();
                    return response()->json(['message' => 'No hemos podido procesar tu operación porque la cuenta bancaria de destino se encuentra temporalmente <b>Bloqueada</b>. Por favor, revisa la cuenta e inténtalo otra vez.'], 409);
                }
                //VARIFICAMOS QUE SEAN DISTINTAS CUENTAS
                if ($params->id_cuenta_bancaria == $params->id_cuenta_bancaria_destino) {
                    DB::rollBack();
                    return response()->json(['message' => 'La cuenta de <b>DESTINO</b> no puede ser igual a la cuenta de <b>ORIGEN</b>, se solicita su correción.'], 409);
                }
                //REGISTRAR OPERACION
                $cuenta->findByDepositoCuenta($params->id_cuenta_bancaria_destino, $params->monto_operacion);
                //@REALIZAMOS EL RETIRO CUENTA ORIGEN Y REGISTRAMOS EL MOVIMIENTO EGRESO
                $cuenta->findByRetiroCuenta($params->id_cuenta_bancaria, $params->monto_operacion);
                $cuenta->findByRegistrarMovimiento($params->id_cuenta_bancaria, $params->monto_operacion, 'EGRESO', null, $opDb->id_operacion, 'OPER. MANUAL - TRANSFERENCIA', $fechaOp);
                //@MOVIMIENTO INGRESO
                $cuenta->findByRegistrarMovimiento($params->id_cuenta_bancaria_destino, $params->monto_operacion, 'INGRESO', null, $opDb->id_operacion, 'OPER. MANUAL - TRANSFERENCIA', $fechaOp);
                // Banco destino contra banco origen; cuentaDestinoValida() corta si es de otra razón.
                $registro->asientoOperacionManual($opDb->id_operacion, $params->id_cuenta_bancaria, 'EGRESO', (float) $params->monto_operacion, $fechaOp, null, $params->id_cuenta_bancaria_destino, $params->observaciones ?? null);
            } else {
                DB::rollBack();
                return response()->json(['message' => 'Tipo de transacción desconocido.'], 409);
            }

            DB::commit();
            return response()->json(['message' => 'Operación realizada con éxito. Se generó su asiento contable.']);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'code' => $th->getCode(),
                'message' => $th->getMessage()
            ], 500);
        }
    }

    /** Conceptos para la Nueva operación, con cuál tiene cuenta contable en la razón (R-00000722 p.14). */
    public function getConceptosOperacion(Request $request, TesRegistroExtractoRepository $registro)
    {
        $sentido = $request->sentido === 'INGRESO' ? 'INGRESO' : 'EGRESO';
        return response()->json($registro->conceptosParaCuenta($request->id_cuenta_bancaria, $sentido));
    }

    public function getEnalazarFacturaObraSocial(
        Request $request,
        TesOperacionesManuelesRepository $operacion,
        ManejadorDeArchivosUtils $storage,
        FacturaRepository $repoFactus
    ) {
        try {
            DB::beginTransaction();
            $params = json_decode($request->data);

            // @SUBIR ARCHIVO
            $archivo = $storage->findBycargarArchivo("COMP_PAG_FAT_" . $params->id_factura . $params->id_operacion, 'tesoreria/operaciones_manuales', $request);

            //@MODIFICAR LA OPERACION MANUAL
            $operacion->findByEnlazarOperacionFacturaObraSocial($params, $archivo);

            //@CONFIRMAMOS LA FACTURA
            if (is_numeric($params->id_factura)) {
                $repoFactus->findByUpdateEstado($params->id_factura, 1);
            }


            DB::commit();
            return response()->json(['message' => 'Operación realizada con éxito.']);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'code' => $th->getCode(),
                'message' => $th->getMessage()
            ], 500);
        }
    }

    public function getListarTransaciones(
        Request $request,
        TesOperacionesManuelesRepository $operacion
    ) {
        $data = [];

        if (!is_null($request->cuenta)) {
            $data = $operacion->findByListarBetweenCuenta($request->desde, $request->hasta, $request->cuenta);
        } else {
            $data = $operacion->findByListarBetween($request->desde, $request->hasta);
        }

        return response()->json($this->soloDeLaRazon($data, $request));
    }

    public function getVerAdjunto(TesOperacionesManuelesRepository $pago, ManejadorDeArchivosUtils $storageFile, Request $request)
    {
        $path = "tesoreria/operaciones_manuales/";
        $data = $pago->findById($request->id);
        $anioTrabaja = Carbon::parse($data->fecha_registra)->year;
        $path .= "{$anioTrabaja}/$data->comprobante";

        return $storageFile->findByObtenerArchivo($path);
    }

    /**
     * Pantalla Cuentas con razón social elegida arriba (2026-11-18): sólo lo de las cuentas de esa
     * razón, así no se mezclan las entidades del grupo. Sin `id_razon`, como antes.
     */
    private function soloDeLaRazon($data, Request $request)
    {
        if (!$request->filled('id_razon')) {
            return $data;
        }
        $ids = \App\Models\Tesoreria\TesCuentasBancariasEntity::where('id_razon', $request->id_razon)
            ->pluck('id_cuenta_bancaria')->map(fn($i) => (int) $i)->all();
        return collect($data)->filter(fn($r) => in_array((int) $r->id_cuenta_bancaria, $ids, true))->values();
    }
}
