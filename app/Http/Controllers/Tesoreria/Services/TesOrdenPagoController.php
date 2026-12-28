<?php

namespace App\Http\Controllers\Tesoreria\Services;

use App\Exports\OrdenesPagoExport;
use App\Http\Controllers\Tesoreria\Repository\TesPagosRepository;
use App\Http\Controllers\Tesoreria\Repository\TesAnticipoRepository;
use App\Http\Controllers\Tesoreria\Repository\TesImputacionFifoRepository;
use App\Http\Controllers\Tesoreria\Repository\TesCuentaCorrienteRepository;
use App\Http\Controllers\Tesoreria\Repository\FacturasOpaRepository;
use App\Http\Controllers\Tesoreria\Repository\TesInstrumentoPagoRepository;
use App\Http\Controllers\Tesoreria\Repository\TestOrdenPagoRepository;
use App\Http\Controllers\Utils\ComprobantesAdjuntosPdf;
use App\Models\Tesoreria\TesOrdenPagoEntity;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Support\Facades\Log;


class TesOrdenPagoController extends Controller
{

    public function getListTipoEstado(TestOrdenPagoRepository $opa)
    {
        return response()->json($opa->findByListTipoEstado());
    }

    public function getFilterOrdenPago(Request $request, TestOrdenPagoRepository $opa)
    {
        $data = [];
        $data = $opa->getFiltroDinamico($request);
        return response()->json($data);
    }

    /**
     * GET /v1/tesoreria/facturas-para-opa
     *
     * Facturas de prestador en Valorización Final con saldo para imputar. Es el listado de
     * Tesorería › Crear OPA. Devuelve `{data, total}` porque pagina del lado del servidor.
     */
    public function getFacturasParaOpa(Request $request, FacturasOpaRepository $repo)
    {
        try {
            return response()->json($repo->listarFacturasParaOpa($request, $request->id_orden_pago));
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    /**
     * POST /v1/tesoreria/generar-opa-agrupada
     * Body: { facturas: [{ id_factura, monto_aplicado }], observaciones?, fecha_emision?, ... }
     *
     * Genera la orden imputando un monto por factura. Reemplaza al botón "Generar OPA" del visor
     * de liquidaciones.
     *
     * No comparte endpoint con `procesar-opa`: ese tiene otro contrato (en edición itera
     * `fechaprobablepagos` y llama a `findByUpdatePagoPorOpa`), y ramificar por la forma del
     * payload pondría en riesgo la pantalla de OPA que ya lo consume.
     *
     * 422 y no 500 para los errores de validación: son cosas que el usuario puede corregir
     * (un monto que se pasa del saldo, facturas de dos prestadores), no fallas del servidor.
     */
    public function getGenerarOpaAgrupada(Request $request, TestOrdenPagoRepository $opa)
    {
        try {
            DB::beginTransaction();

            $generada = $opa->procesarOpaAgrupada($request);

            DB::commit();

            $cantidad = count((array) $request->facturas);
            $detalle = $cantidad > 1 ? "con {$cantidad} facturas" : 'para la factura seleccionada';

            return response()->json([
                'message' => "Se generó la orden de pago {$generada->num_orden_pago} {$detalle}.",
                'id_orden_pago' => $generada->id_orden_pago,
                'num_orden_pago' => $generada->num_orden_pago,
            ]);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json(['message' => $th->getMessage()], 422);
        }
    }

    /**
     * PUT /v1/tesoreria/opa/{idOpa}/cronograma
     * Body: { cuotas: [{ fecha_probable_pago }] }
     *
     * Corrige las fechas de una OPA ya generada. Desde que el cronograma se define al crear la
     * orden, éste es el único lugar donde se lo puede cambiar — y sólo mientras no haya ningún
     * pago cargado (el repositorio explica por qué la guarda es "ningún abono" y no "nada
     * cobrado").
     *
     * 422, igual que al generar: lo que corta acá son cosas que el operador puede arreglar.
     */
    public function getEditarCronograma($idOpa, Request $request, TestOrdenPagoRepository $opa)
    {
        try {
            DB::beginTransaction();

            $boleta = $opa->editarCronogramaDeOpa($idOpa, (array) ($request->cuotas ?? []));

            DB::commit();

            $cantidad = count((array) $request->cuotas);

            return response()->json([
                'message' => $cantidad > 1
                    ? "Se guardó el cronograma en {$cantidad} cuotas."
                    : 'Se guardó la fecha de pago.',
                'id_pago' => $boleta->id_pago,
            ]);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json(['message' => $th->getMessage()], 422);
        }
    }

    public function getProcesar(Request $request, TestOrdenPagoRepository $opa, TesPagosRepository $pagosRepo)
    {
        try {
            // Este endpoint sólo MODIFICA. Sin id creaba una OPA por el camino viejo (findByCreate):
            // sin cronograma ni validación de razón social. Las OPAs nacen sólo en
            // Pagos › Generar OPA (procesarOpaAgrupada). T-00001235, 2026-11-03.
            if (empty($request->id_orden_pago)) {
                return response()->json([
                    'message' => 'Las órdenes de pago sólo se generan desde Pagos › Generar OPA.',
                ], 422);
            }

            foreach ((array) $request->fechaprobablepagos as $fechaProbable) {
                if (empty($fechaProbable['fecha_probable_pago'])) {
                    return response()->json(['message' => 'Hay fechas de pago sin completar. Revisá la lista antes de continuar.'], 422);
                }
            }

            DB::beginTransaction();
            $opa->findByUpdate($request);
            $pagosRepo->findByUpdatePagoPorOpa($request, $request->id_orden_pago);
            $menssage = "OPA actualizo con éxito.";

            DB::commit();
            return response()->json(['message' => $menssage]);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'code' => $th->getCode(),
                'message' => $th->getMessage()
            ], 500);
        }
    }

    public function getModificarEstado(Request $request, TestOrdenPagoRepository $opa)
    {
        $tes = $opa->findByUpdateEstado($request->id_orden_pago, $request->id_estado_orden_pago, $request->motivo);
        return response()->json(['message' => "OPA {$tes->estado->descripcion_estado} con éxito"]);
    }

    /**
     * POST /v1/tesoreria/anular-opa
     * Body: { id_orden_pago, motivo }
     *
     * Anula la orden SIN reemplazarla: se usa cuando directamente no tendría que existir.
     * Sus facturas vuelven a estar disponibles para una orden nueva.
     *
     * 409 cuando choca contra una guarda (pagos confirmados, eCheq ya emitidos): el mensaje
     * viene redactado para el usuario.
     */
    public function getAnularOpa(Request $request, TestOrdenPagoRepository $opa)
    {
        try {
            $idOpa  = $request->input('id_orden_pago');
            $motivo = $request->input('motivo');

            if (!$idOpa) {
                return response()->json(['message' => 'id_orden_pago es requerido'], 422);
            }

            if (is_null($motivo) || trim((string) $motivo) === '') {
                return response()->json(['message' => 'El motivo de la anulacion es requerido'], 422);
            }

            $res = $opa->anularOpa($idOpa, $motivo);

            if (!$res['ok']) {
                return response()->json(['message' => $res['message']], 409);
            }

            return response()->json([
                'message' => $res['message'],
                'data'    => ['anulada' => $res['anulada']],
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Error anular OPA: ' . $e->getMessage());
            return response()->json(['message' => 'Error al anular la orden de pago'], 500);
        }
    }

    /**
     * GET /v1/tesoreria/opas-automaticas?tipo=&buscar=&id_locatorio=&page=&per_page=100
     *
     * OPAs que el sistema viejo creó solo y quedaron PENDIENTES sin cronograma (criterio en
     * `TestOrdenPagoRepository::sqlOpaAutomatica`). Es el listado del modal de Generar OPA.
     * Devuelve `{data, total, motivo}`; `motivo` es el texto precargado de la anulación.
     */
    public function getOpasAutomaticas(Request $request, TestOrdenPagoRepository $opa)
    {
        try {
            return response()->json($opa->listarOpasAutomaticas($request));
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    /**
     * POST /v1/tesoreria/anular-opas-automaticas
     * Body: { ids: [id_orden_pago...] }  ó  { todas: true, tipo?, buscar?, id_locatorio? }
     *
     * Anula en lote. Cada OPA se revalida en el backend; las que no pasan se informan en
     * `errores` sin frenar al resto.
     */
    public function getAnularOpasAutomaticas(Request $request, TestOrdenPagoRepository $opa)
    {
        try {
            if (empty($request->todas) && empty($request->ids)) {
                return response()->json(['message' => 'No se seleccionó ninguna orden de pago.'], 422);
            }

            // "Todas" pueden ser miles: cada anulación es corta, pero en serie superan el límite.
            set_time_limit(0);

            $res = $opa->anularOpasAutomaticas($request);

            $msg = "Se anularon {$res['anuladas']} orden(es) de pago.";
            if (count($res['errores'])) {
                $msg .= ' ' . count($res['errores']) . ' no se pudieron anular.';
            }

            return response()->json(['message' => $msg] + $res);
        } catch (\Throwable $th) {
            Log::error('Error anulando OPAs automáticas: ' . $th->getMessage());
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    /**
     * POST /v1/tesoreria/anular-reemitir-opa
     * Body: { id_orden_pago, motivo }
     *
     * Anula la OP y emite otra por las mismas facturas, dejando el vinculo entre las dos.
     * 409 cuando choca contra una guarda (pagos confirmados, eCheq ya emitidos): el mensaje
     * viene redactado para el usuario.
     */
    public function getAnularYReemitir(Request $request, TestOrdenPagoRepository $opa)
    {
        try {
            $idOpa  = $request->input('id_orden_pago');
            $motivo = $request->input('motivo');

            if (!$idOpa) {
                return response()->json(['message' => 'id_orden_pago es requerido'], 422);
            }

            if (is_null($motivo) || trim((string) $motivo) === '') {
                return response()->json(['message' => 'El motivo de la anulacion es requerido'], 422);
            }

            $res = $opa->anularYReemitir($idOpa, $motivo);

            if (!$res['ok']) {
                return response()->json(['message' => $res['message']], 409);
            }

            return response()->json([
                'message' => $res['message'],
                'data'    => ['anulada' => $res['anulada'], 'nueva' => $res['nueva']],
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Error anular y reemitir OPA: ' . $e->getMessage());
            return response()->json(['message' => 'Error al anular y reemitir la orden de pago'], 500);
        }
    }

    /**
     * GET /v1/tesoreria/cadena-reemplazos-opa/{id}
     * Cadena completa de reemplazos, de la mas vieja a la mas nueva.
     */
    public function getCadenaReemplazos($id, TestOrdenPagoRepository $opa)
    {
        try {
            return response()->json($opa->cadenaDeReemplazos($id), 200);
        } catch (\Throwable $e) {
            Log::error('Error obtener cadena de reemplazos: ' . $e->getMessage());
            return response()->json(['message' => 'Error al obtener la cadena de reemplazos'], 500);
        }
    }

    /**
     * GET /v1/tesoreria/imputacion-fifo-opa/{id}
     *
     * Que facturas de la OP quedaron cubiertas por lo efectivamente pagado, de la mas vieja a
     * la mas nueva. Se calcula al vuelo: no hay un dato guardado que pueda quedar desfasado.
     */
    public function getImputacionFifo($id, TesImputacionFifoRepository $fifo)
    {
        try {
            return response()->json($fifo->distribuir($id), 200);
        } catch (\Throwable $e) {
            Log::error('Error calcular imputacion FIFO: ' . $e->getMessage());
            return response()->json(['message' => 'Error al calcular la imputacion'], 500);
        }
    }

    /**
     * GET /v1/tesoreria/estado-pago-factura/{id}
     *
     * Estado de pago de una factura segun lo efectivamente cobrado, sumando todas las OPs vivas
     * que la imputan.
     */
    public function getEstadoPagoFactura($id, TesImputacionFifoRepository $fifo)
    {
        try {
            return response()->json($fifo->estadoDeFactura($id), 200);
        } catch (\Throwable $e) {
            Log::error('Error obtener estado de pago de factura: ' . $e->getMessage());
            return response()->json(['message' => 'Error al obtener el estado de la factura'], 500);
        }
    }

    /**
     * POST /v1/tesoreria/anticipos
     * Body: { id_beneficiario, tipo_beneficiario: PROVEEDOR|PRESTADOR, monto, observaciones? }
     */
    public function getCrearAnticipo(Request $request, TesAnticipoRepository $ant)
    {
        try {
            // `id_razon` es obligatoria: sin ella no se puede validar de qué cuenta sale la plata
            // (el anticipo no tiene facturas de donde derivarla). Ver CLAUDE.md. (2026-09-25)
            foreach (['id_beneficiario', 'tipo_beneficiario', 'monto', 'id_razon'] as $campo) {
                if (is_null($request->input($campo)) || $request->input($campo) === '') {
                    return response()->json(['message' => "{$campo} es requerido"], 422);
                }
            }

            // Todo o nada: si el cronograma no valida (fecha absurda o repetida), no tiene que
            // quedar la OPA suelta, PENDIENTE y sin boleta. (2026-12-28)
            $a = DB::transaction(fn() => $ant->crearAnticipo(
                $request->input('id_beneficiario'),
                $request->input('tipo_beneficiario'),
                $request->input('monto'),
                $request->input('observaciones'),
                // Las fechas de pago, para que nazca con boleta y ya aparezca en Pagos.
                (array) ($request->input('cuotas') ?? []),
                $request->input('id_razon')
            ));

            return response()->json([
                'message' => "Anticipo {$a->num_orden_pago} creado",
                'data'    => $a,
            ], 201);
        } catch (QueryException $e) {
            Log::error('Error crear anticipo: ' . $e->getMessage());
            return response()->json(['message' => 'Error al crear el anticipo'], 500);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    /**
     * POST /v1/tesoreria/anticipos/aplicar
     * Body: { id_anticipo, lineas: [{ id_factura, monto }], observaciones? }
     */
    public function getAplicarAnticipo(Request $request, TesAnticipoRepository $ant)
    {
        try {
            $idAnticipo = $request->input('id_anticipo');
            $lineas     = $request->input('lineas', []);

            if (!$idAnticipo) {
                return response()->json(['message' => 'id_anticipo es requerido'], 422);
            }

            if (!is_array($lineas) || empty($lineas)) {
                return response()->json(['message' => 'Hay que enviar al menos una factura'], 422);
            }

            $ap = $ant->aplicarAFacturas($idAnticipo, $lineas, $request->input('observaciones'));

            return response()->json([
                'message' => "Anticipo aplicado en {$ap->num_orden_pago}",
                'data'    => $ap,
            ], 201);
        } catch (QueryException $e) {
            Log::error('Error aplicar anticipo: ' . $e->getMessage());
            return response()->json(['message' => 'Error al aplicar el anticipo'], 500);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    /**
     * GET /v1/tesoreria/anticipos-con-saldo?id_beneficiario=&tipo_beneficiario=
     */
    /**
     * GET /v1/tesoreria/anticipos?tipo_beneficiario=&texto=&solo_con_saldo=
     *
     * El listado de la pantalla: todos los anticipos, de todos los beneficiarios. A diferencia de
     * `getAnticiposConSaldo`, que es el detalle de UNO y exige el id, éste se puede abrir sin
     * saber a quién buscar — que era el problema de la pantalla. (2026-09-25)
     */
    public function getListarAnticipos(Request $request, TesAnticipoRepository $ant)
    {
        try {
            $soloConSaldo = $request->query('solo_con_saldo');

            return response()->json(
                $ant->listarAnticipos(
                    $request->query('tipo_beneficiario'),
                    $request->query('texto'),
                    // Por defecto TODOS los vigentes: un anticipo recién creado todavía no
                    // tiene saldo (se genera al pagarlo), y filtrándolo por saldo el operador lo
                    // crea y lo ve desaparecer. Se acota sólo si lo piden.
                    in_array((string) $soloConSaldo, ['1', 'true', 'si'], true)
                ),
                200
            );
        } catch (\Throwable $e) {
            Log::error('Error listar anticipos: ' . $e->getMessage());
            return response()->json(['message' => 'Error al listar los anticipos'], 500);
        }
    }

    /**
     * GET /v1/tesoreria/anticipos/{id}/detalle
     *
     * Cabecera, historial de aplicaciones y evolución del saldo de un anticipo. Es el punto 5 del
     * doc UX/UI: la trazabilidad de cómo se fue consumiendo. (2026-10-01)
     */
    public function getDetalleAnticipo($id, TesAnticipoRepository $ant)
    {
        try {
            return response()->json($ant->detalleAnticipo($id), 200);
        } catch (\Throwable $e) {
            Log::error('Error detalle de anticipo: ' . $e->getMessage());
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function getAnticiposConSaldo(Request $request, TesAnticipoRepository $ant)
    {
        try {
            $id   = $request->query('id_beneficiario');
            $tipo = $request->query('tipo_beneficiario');

            if (!$id || !$tipo) {
                return response()->json(['message' => 'id_beneficiario y tipo_beneficiario son requeridos'], 422);
            }

            return response()->json([
                'saldo_a_favor' => $ant->saldoAFavor($id, $tipo),
                'anticipos'     => $ant->anticiposConSaldo($id, $tipo),
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Error listar anticipos con saldo: ' . $e->getMessage());
            return response()->json(['message' => 'Error al listar los anticipos'], 500);
        }
    }

    /**
     * GET /v1/tesoreria/cuenta-corriente?id_beneficiario=&tipo_beneficiario=&desde=&hasta=&criterio=&vista=
     *
     * Cuenta corriente del prestador o proveedor: resumen, movimientos y anticipos con saldo.
     */
    public function getCuentaCorriente(Request $request, TesCuentaCorrienteRepository $cc)
    {
        try {
            $id   = $request->query('id_beneficiario');
            $tipo = $request->query('tipo_beneficiario');

            if (!$id || !$tipo) {
                return response()->json(['message' => 'id_beneficiario y tipo_beneficiario son requeridos'], 422);
            }

            return response()->json(
                $cc->cuentaCorriente(
                    $id,
                    $tipo,
                    $request->query('desde'),
                    $request->query('hasta'),
                    // recepcion (por defecto) | comprobante | emision_opa
                    $request->query('criterio'),
                    // economica (por defecto) | financiera: pagos por medio de pago (R-00000727)
                    $request->query('vista')
                ),
                200
            );
        } catch (\Throwable $e) {
            Log::error('Error obtener cuenta corriente: ' . $e->getMessage());
            return response()->json(['message' => 'Error al obtener la cuenta corriente'], 500);
        }
    }

    /**
     * GET /v1/tesoreria/cuenta-corriente/excel?id_beneficiario=&tipo_beneficiario=&desde=&hasta=&criterio=&saldo=
     *
     * La cuenta corriente a Excel con UN saldo: `saldo=economico` (por defecto) o `financiero`.
     * Mismos filtros que la pantalla; cada pago nombra las facturas que canceló.
     */
    public function exportCuentaCorriente(Request $request, TesCuentaCorrienteRepository $cc)
    {
        $id   = $request->query('id_beneficiario');
        $tipo = $request->query('tipo_beneficiario');

        if (!$id || !$tipo) {
            return response()->json(['message' => 'id_beneficiario y tipo_beneficiario son requeridos'], 422);
        }

        try {
            $saldo = $request->query('saldo') === 'financiero' ? 'financiero' : 'economico';

            return Excel::download(
                new \App\Exports\CuentaCorrienteExport(
                    $cc, $id, $tipo, $request->query('desde'), $request->query('hasta'),
                    $request->query('criterio'), $saldo
                ),
                "cuenta-corriente-{$id}-{$saldo}.xlsx"
            );
        } catch (\Throwable $e) {
            Log::error('Error exportar cuenta corriente: ' . $e->getMessage());
            return response()->json(['message' => 'Error al exportar la cuenta corriente'], 500);
        }
    }

    /**
     * GET /v1/tesoreria/cuenta-corriente-beneficiarios?tipo_beneficiario=&texto=
     *
     * Buscador de prestadores/proveedores que tengan movimientos de cuenta corriente.
     */
    public function getBeneficiariosCuentaCorriente(Request $request, TesCuentaCorrienteRepository $cc)
    {
        try {
            $tipo = $request->query('tipo_beneficiario');

            if (!$tipo) {
                return response()->json(['message' => 'tipo_beneficiario es requerido'], 422);
            }

            // `solo_con_movimientos=0` para el alta de anticipos: ahi hay que poder elegir a
            // cualquiera, tenga facturas o no.
            $soloConMovimientos = $request->query('solo_con_movimientos', '1') !== '0';

            return response()->json(
                $cc->buscarBeneficiarios($tipo, $request->query('texto'), 25, $soloConMovimientos),
                200
            );
        } catch (\Throwable $e) {
            Log::error('Error buscar beneficiarios de cuenta corriente: ' . $e->getMessage());
            return response()->json(['message' => 'Error al buscar beneficiarios'], 500);
        }
    }

    /**
     * GET /v1/tesoreria/anticipos-facturas-aplicables?id_beneficiario=&tipo_beneficiario=
     */
    public function getFacturasAplicables(Request $request, TesAnticipoRepository $ant)
    {
        try {
            // Se pide por ANTICIPO: el backend saca de ahí beneficiario y razón social, así la
            // pantalla no puede pedir facturas de otra entidad del grupo. Por beneficiario solo,
            // un anticipo de GRUPO ALBA ofrecía facturas de MEDICINA. (2026-10-01)
            $idAnticipo = $request->query('id_anticipo');

            if (!$idAnticipo) {
                return response()->json(['message' => 'id_anticipo es requerido'], 422);
            }

            return response()->json($ant->facturasAplicablesDeAnticipo($idAnticipo), 200);
        } catch (\Throwable $e) {
            Log::error('Error listar facturas aplicables: ' . $e->getMessage());
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function printOrderPay($id)
    {
        $query = TesOrdenPagoEntity::with([
            'estado',
            'opadetalle',
            'opadetalle.detallefc',
            'opadetalle.detallefc.razonSocial',
            'proveedor.datosBancarios',
            'proveedor.tipoIva',
            'prestador.datosBancarios',
            'prestador.tipoIva',
            'pagos',
            'pagos.formaPago',
            'pagos.cuenta.entidadBancaria',
            // Solo abonos VIVOS: un eCheq anulado o rechazado no va en el comprobante — es un
            // documento que sale al proveedor, no puede listar pagos que se dieron de baja. Y al
            // excluirlos, la fecha que quedó liberada vuelve a salir como pendiente de emisión,
            // que es lo correcto: está de nuevo en "A emitir". (2026-09-07)
            'pagos.pagosParciales' => fn($q) => $q->vivos(),
            'pagos.fechaprobablepagos',
            'pagos.pagosParciales.bancoEmisor',
            'pagos.pagosParciales.estadoInstrumento',
            // Los comprobantes de pago se anexan al final del PDF. (2026-09-23)
            'pagos.comprobantes',
        ])->where('id_orden_pago', $id)
            ->first();

        Carbon::setLocale('es');
        $debito = 0;
        if ($query && $query->opadetalle) {
            foreach ($query->opadetalle as $detalle) {
                $debito += $detalle->detallefc->total_debitado_liquidacion ?? 0;
            }
        }

        // Instrumentos del circuito nuevo (eCheq). Los pagos viejos no tienen estado de
        // instrumento y siguen saliendo por el bloque de "pagosParciales" de siempre.
        // Cada eCheq es un ABONO de la boleta, no la boleta misma (ver 2026_09_04_100900).
        $instrumentos = ($query?->pagos ?? collect())
            ->flatMap(fn($p) => $p->pagosParciales ?? collect())
            ->filter(fn($a) => !is_null($a->id_estado_instrumento))
            ->values();

        // Desde el 2026-09-05, Confirmar OPA solo deja el cronograma (fecha + cuota): el
        // instrumento (monto y forma de pago) nace despues, al emitir cada fecha. Estas son
        // las fechas que ya se planificaron pero todavia no tienen su pago emitido -> sin
        // esto, imprimir la orden recien confirmada salia sin sello y sin ningun dato.
        // Una fecha esta cubierta si tiene CUALQUIER abono vivo, tenga o no estado de instrumento.
        //
        // Antes se miraban solo los `$instrumentos` (los del circuito de eCheq). Una transferencia
        // cargada desde Confirmar Pago tiene `id_estado_instrumento` en NULL, asi que no entraba
        // en esa lista y su fecha seguia saliendo como "Pendiente de emitir" — la misma cuota
        // aparecia DOS veces: una como pendiente y otra como el pago que la cubre. Se vio en la
        // OPA-1413 (id 4524): la transferencia de $100.000 ocupa la fecha 220 y esa fecha salia
        // igual en la lista de pendientes. (2026-09-10)
        //
        // `pagosParciales` ya viene filtrado por `vivos()`, asi que un abono anulado no tapa su
        // fecha: vuelve a figurar como pendiente, que es lo correcto.
        $abonosVivos = ($query?->pagos ?? collect())
            ->flatMap(fn($p) => $p->pagosParciales ?? collect());

        $idsFechaOcupada = $abonosVivos->pluck('id_fecha_probable')->filter()->unique();

        $fechasPendientes = ($query?->pagos ?? collect())
            ->flatMap(fn($p) => $p->fechaprobablepagos ?? collect())
            ->reject(fn($f) => $idsFechaOcupada->contains($f->id_fecha_probable))
            ->sortBy('orden_cuotas')
            ->values();

        // Numero de cuota real de cada abono, para no mostrar el indice del loop: con dos abonos
        // el comprobante decia "1" y "2" sin importar que cuotas del cronograma cubrian.
        $cuotaPorFecha = ($query?->pagos ?? collect())
            ->flatMap(fn($p) => $p->fechaprobablepagos ?? collect())
            ->pluck('orden_cuotas', 'id_fecha_probable');

        // ¿El comprobante todavía no es definitivo? Falta algún número del banco, o quedan cuotas
        // del cronograma sin un pago que las cubra.
        //
        // Un número PROVISORIO cuenta como faltante. Antes se miraba solo `empty()`, y desde que
        // existe el provisorio (2026-09-15) un `PROV-4123` no está vacío: el comprobante salía
        // sellado como DEFINITIVO e imprimía ese número inventado como si fuera el del banco.
        //
        // Ya NO se imprime ningún sello en el PDF. El de "PENDIENTE DE EMISION - COPIA PARA
        // TESORERIA" era de uso interno y no corresponde en un documento que ve el prestador; el
        // aviso vive ahora en la pantalla, antes de imprimir o enviar. (2026-09-23)
        $faltanNumeros = $instrumentos->contains(
            fn($p) => empty(trim((string) $p->numero_echeq))
                || TesInstrumentoPagoRepository::tieneNumeroProvisorio($p)
        );

        $comprobanteProvisorio = $faltanNumeros || $fechasPendientes->isNotEmpty();

        // Lo que REALMENTE hay que pagar y lo que REALMENTE se entregó.
        //
        // El comprobante calculaba el total como `monto_orden_pago - debito`, o sea partiendo de
        // la cabecera. Esa puede estar desincronizada con lo imputado (ver
        // revisar-cabeceras-desincronizadas.md), y entonces el total impreso no coincide ni con
        // las facturas listadas arriba ni con lo que el sistema deja pagar. `montoPagableOpa()`
        // es el mismo criterio que usa el freno de sobrepago y el modal de Confirmar Pago.
        //
        // Y la columna "Valores Entregados" cerraba con ese mismo total: mostraba lo A PAGAR
        // debajo de una lista de pagos, así que el numero no era la suma de las filas de arriba.
        // Ahora cierra con lo entregado y lo que falta. (2026-09-10)
        $montoPagable = (new TestOrdenPagoRepository())->montoPagableOpa($id);

        if ($montoPagable <= 0) {
            $montoPagable = max(0, (float) ($query?->monto_orden_pago ?? 0) - $debito);
        }

        $totalEntregado = $instrumentos->sum(fn($i) => (float) $i->monto_pago)
            + ($query?->pagos ?? collect())
                ->flatMap(fn($p) => $p->pagosParciales ?? collect())
                ->filter(fn($a) => is_null($a->id_estado_instrumento))
                ->sum(fn($a) => (float) $a->monto_pago);

        // La entidad del grupo que paga, para el membrete del comprobante.
        //
        // La plantilla la sacaba de `$facturas[0]->detallefc->razonSocial`, y con una orden SIN
        // facturas —un ANTICIPO— ese `[0]` sobre una colección vacía reventaba el PDF entero con
        // "Undefined array key 0". Ahora se resuelve acá: las facturas primero y, si no hay, la
        // razón propia de la orden (ver 2026_09_25_100000). Reportado sobre la OPA-16580.
        // (2026-09-25)
        $razonEmisora = $query?->opadetalle?->first()?->detallefc?->razonSocial;

        if (!$razonEmisora && !empty($query?->id_razon)) {
            $razonEmisora = DB::table('tb_razones_sociales')->where('id_razon', $query->id_razon)->first();
        }

        // Anticipos en el comprobante (reclamo "Incidencias Anticipos", 2026-10-19). Sólo cambia lo
        // impreso: los montos de la orden quedan como están.
        //  - ANTICIPO: a qué facturas se aplicó y cuánto les queda.
        //  - NORMAL: los anticipos ya aplicados a sus facturas, como valor entregado, para que la
        //    factura figure por su total y se vea quién cubrió la diferencia.
        $antRepo = app(TesAnticipoRepository::class);
        $aplicacionesAnticipo = [];
        $anticiposAplicados = [];

        if ($query?->tipo_opa === TesAnticipoRepository::TIPO_ANTICIPO) {
            $aplicacionesAnticipo = $antRepo->aplicacionesParaComprobante($query->id_orden_pago);
        } elseif ($query?->tipo_opa !== TesAnticipoRepository::TIPO_APLICACION) {
            $anticiposAplicados = $antRepo->anticiposAplicadosAFacturas(
                ($query?->opadetalle ?? collect())->pluck('id_factura')->filter()->unique()->values()->all()
            );
        }

        $totalAnticipos = round(array_sum(array_column($anticiposAplicados, 'monto')), 2);

        // El débito impreso es lo que suman las filas menos lo que se paga, así cierran con el
        // total. Las filas muestran el total de la factura cuando la orden la cubre entera
        // (`importeFacturaEnOrden`), y ahí el débito sale completo: con la imputación neta daba
        // $0 (T-00001229, 2026-10-22). Con una imputación parcial, lo imputado. (2026-10-06)
        $anticipoPorFactura = [];
        foreach ($anticiposAplicados as $ap) {
            $anticipoPorFactura[$ap['id_factura']] = ($anticipoPorFactura[$ap['id_factura']] ?? 0) + $ap['monto'];
        }
        $importeFilas = (float) ($query?->opadetalle ?? collect())->sum(
            fn($d) => TestOrdenPagoRepository::importeFacturaEnOrden($d, (float) ($anticipoPorFactura[$d->id_factura] ?? 0))
        );
        if ($importeFilas > 0) {
            $debito = max(0, round($importeFilas - $montoPagable - $totalAnticipos, 2));
        }

        $datos = [
            "aplicaciones_anticipo" => $aplicacionesAnticipo,
            "anticipos_aplicados" => $anticiposAplicados,
            "total_anticipos" => $totalAnticipos,
            "razon_emisora" => $razonEmisora,
            "cuota_por_fecha" => $cuotaPorFecha,
            "monto_pagable" => round($montoPagable, 2),
            "total_entregado" => round($totalEntregado, 2),
            "total_restante" => round(max(0, $montoPagable - $totalEntregado), 2),
            "instrumentos" => $instrumentos,
            "fechas_pendientes" => $fechasPendientes,
            "comprobante_provisorio" => $comprobanteProvisorio,
            "comprobante_nro" => $query?->num_orden_pago,
            // NORMAL / ANTICIPO / APLICACION: el PDF de un anticipo tiene que decirlo (testeo 2026-10-14).
            "tipo_opa" => $query?->tipo_opa,
            "fecha_emision" => $query?->fecha_emision,
            "cuit_proveedor" => $query?->proveedor ? $query?->proveedor?->cuit : $query?->prestador?->cuit,
            "nombre_proveedor" => $query?->proveedor ? $query?->proveedor?->razon_social : $query?->prestador?->razon_social,
            "cbu_proveedor" => $query?->proveedor ? $query?->proveedor?->datosBancarios?->cbu_cuenta : $query?->prestador?->datosBancarios?->cbu_cuenta,
            "iva_proveedor" => $query?->proveedor ? $query?->proveedor?->tipoIva?->descripcion_iva : $query?->prestador?->tipoIva?->descripcion_iva,
            "domicilio_proveedor" => $query?->proveedor ? $query?->proveedor?->direccion : $query?->prestador?->direccion,
            "facturas" => $query?->opadetalle ?? null,
            "total" => $query?->monto_orden_pago,
            "pagos" => $query?->pagos ?? null,
            "fecha_pago" => $query?->fecha_confirma_pago,
            "debito" => $debito,
            "totalPagos" => !empty($query?->pagos) && count($query?->pagos) > 0
                ? number_format((float) $query?->monto_orden_pago, 2, '.', '')
                : '0.00',
            "razon_social" => "PRUEBA",
            "observaciones" => optional($query->pagos->first())->observaciones
                ?? $query->observaciones
                ?? null,
            "pagosParciales" => $query?->pagos?->pluck('pagosParciales')?->flatten() ?? collect()
        ];

        $pdf = PDF::loadView('orden_pago', $datos);
        $pdf->setPaper('A4');

        // La orden sale junto con los comprobantes de pago adjuntos, en un solo documento: es lo
        // que se le manda al prestador, y hasta ahora había que bajar el comprobante aparte, uno
        // por uno, desde el listado de pagos. (2026-09-23)
        //
        // `anexar()` nunca tira abajo la descarga: si un adjunto no se puede incrustar lo omite y
        // lo informa en la hoja separadora (ver la limitación del parser en esa clase).
        $adjuntos = $this->comprobantesDeLaOrden($query);

        if (empty($adjuntos)) {
            return $pdf->download('recibo-pago-' . $query->id_orden_pago . '.pdf');
        }

        $unido = (new ComprobantesAdjuntosPdf())->anexar($pdf->output(), $adjuntos);

        return response($unido['pdf'], 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="recibo-pago-' . $query->id_orden_pago . '.pdf"',
            // Para que la pantalla pueda avisar si quedó alguno afuera, sin abrir el PDF.
            'X-Comprobantes-Omitidos' => (string) count($unido['omitidos']),
        ]);
    }

    /**
     * Los comprobantes vivos de todas las boletas de la orden, ya resueltos a una ruta de disco.
     *
     * El año va en la ruta porque así se guardan (`findByCargaMasivaArchivos`), y se toma de
     * `fecha_registra` del comprobante — no del año actual: un comprobante cargado en 2026 sigue
     * estando en la carpeta 2026 cuando se imprima la orden en 2027.
     */
    private function comprobantesDeLaOrden($orden): array
    {
        $adjuntos = [];

        foreach (($orden?->pagos ?? collect()) as $boleta) {
            foreach (($boleta->comprobantes ?? collect()) as $comp) {
                if ((string) ($comp->estado ?? '1') !== '1') {
                    continue;
                }

                $anio = Carbon::parse($comp->fecha_registra)->year;

                $adjuntos[] = [
                    'ruta'   => storage_path("app/public/tesoreria/comprobantes_pago/{$anio}/{$comp->nombre_archivo}"),
                    'nombre' => $comp->nombre_archivo,
                ];
            }
        }

        return $adjuntos;
    }

    public function exportOrdenesPago(Request $request)
    {
        return Excel::download(new OrdenesPagoExport($request), 'OrdenesPago.xlsx');
    }

    public function printMultiplePago(Request $request)
    {
        $query = TesOrdenPagoEntity::with([
            'estado',
            'factura.razonSocial',
            'factura.tipoComprobante',
            'proveedor.datosBancarios',
            'proveedor.tipoIva',
            'prestador.datosBancarios',
            'prestador.tipoIva',
            'pagos.formaPago',
            'pagos.cuenta.entidadBancaria',
            // Igual que en printOrderPay: un eCheq anulado o rechazado no va en el comprobante.
            'pagos.pagosParciales' => fn($q) => $q->vivos(),
        ])->whereRelation('factura', 'id_factura', $id)
            ->first();

        Carbon::setLocale('es');
        $fecha = Carbon::parse($query?->factura?->periodo);

        $datos = [
            "comprobante_nro" => $query?->num_orden_pago,
            // NORMAL / ANTICIPO / APLICACION: el PDF de un anticipo tiene que decirlo (testeo 2026-10-14).
            "tipo_opa" => $query?->tipo_opa,
            "fecha_emision" => $query?->fecha_emision,
            "cuit_proveedor" => $query?->proveedor ? $query->proveedor->cuit : $query?->prestador->cuit,
            "nombre_proveedor" => $query?->proveedor ? $query->proveedor->razon_social : $query?->prestador->razon_social,
            "cbu_proveedor" => $query?->proveedor ? $query->proveedor->datosBancarios?->cbu_cuenta : $query?->prestador->datosBancarios?->cbu_cuenta,
            "iva_proveedor" => $query?->proveedor ? $query->proveedor->tipoIva->descripcion_iva : $query?->prestador->tipoIva->descripcion_iva,
            "domicilio_proveedor" => $query?->proveedor ? $query->proveedor->direccion : $query?->prestador->direccion,
            "tipo_comprobante" => $query?->factura?->tipoComprobante?->descripcion,
            "numero_comprobante" => $query?->factura?->numero,
            "facturas" => [$query?->factura],
            "total" => $query?->monto_orden_pago,
            "pagos" => $query?->pagos,
            "fecha_pago" => $query?->fecha_confirma_pago,
            "debito" => $query?->factura?->total_debitado_liquidacion,
            "totalPagos" => !empty($query?->pagos) && count($query?->pagos) > 0
                ? number_format((float) $query?->monto_orden_pago, 2, '.', '')
                : '0.00',
            "razon_social" => $query?->factura->razonSocial,
            "observaciones" => 'PRESTACIÓN ' . strtoupper($fecha->translatedFormat('F')) . ' ' . $fecha->year,
            "pagosParciales" => $query->pagos->pluck('pagosParciales')->flatten()
        ];

        $pdf = PDF::loadView('pago_multiple.multiple_pago', $datos);
        $pdf->setPaper('A4');
        return $pdf->download('recibo-pago-' . $query->id_orden_pago . '.pdf');
    }
}
