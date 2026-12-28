<?php

namespace App\Http\Controllers\Tesoreria\Repository;

use App\Http\Controllers\Utils\RazonesInactivas;
use App\Models\Tesoreria\TesFechaProbablePagoEntity;
use App\Http\Controllers\Tesoreria\Repository\TesInstrumentoPagoRepository;
use App\Models\Tesoreria\TestChequesEntity;
use App\Models\Tesoreria\TesPagoEntity;
use App\Models\Tesoreria\TesPagosParciales;
use App\Models\Tesoreria\TestDetalleComprobantesPagoEntity;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Models\Tesoreria\TesPagoDetalleEntity;
use App\Models\Tesoreria\TesOrdenPagoEntity;
use App\Models\Tesoreria\TesEstadoOrdenPagoEntity;
use App\Models\Tesoreria\TesEstadoPagoEntity;
use App\Models\Tesoreria\TesFacturasOpaEntity;
use App\Http\Controllers\Tesoreria\Repository\FacturasOpaRepository;
use App\Models\Tesoreria\PagoRetencionesEntity;

class TesPagosRepository
{
    private $user;
    private $fechaActual;

    public function __construct()
    {
        $this->user = Auth::user();
        $this->fechaActual = Carbon::now('America/Argentina/Buenos_Aires');
    }

    public function findByCrearPago($params)
    {
        $pago = TesPagoEntity::create([
            'id_orden_pago'         => $params['id_orden_pago'],
            'id_cuenta_bancaria'    => $params['id_cuenta_bancaria'],
            'fecha_registra'        => $this->fechaActual,
            'fecha_confirma_pago'   => $params['fecha_confirma_pago'],
            'anticipo'              => $params['anticipo'],
            'comprobante'           => $params['comprobante'],
            'id_forma_pago'         => $params['id_forma_pago'],
            'monto_pago'            => $params['monto_pago'],
            'observaciones'         => $params['observaciones'],
            'id_estado_orden_pago'  => $params['id_estado_orden_pago'],
            'id_usuario'            => $this->user->cod_usuario,
            'monto_opa'             => $params['monto_opa'],
            'recursor'              => $params['recursor'],
            'fecha_probable_pago'   => null,
            'tipo_factura'          => $params['tipo_factura'],
            'pago_emergencia'       => $params['pago_emergencia'],
        ]);

        // Confirmar la orden define SOLO el cronograma: en que fechas se va a pagar y en
        // cuantas cuotas. El monto y la forma de pago se deciden al emitir cada pago, que es
        // cuando Tesoreria sabe con que lo va a pagar. Ver 2026_09_04_101000. (2026-09-04)
        foreach ($params['cuotas'] as $cuotas) {
            TesInstrumentoPagoRepository::validarFechaPactada($cuotas['fecha_probable_pago']);
            TesFechaProbablePagoEntity::create([
                'fecha_registra' => $this->fechaActual,
                'fecha_probable_pago' => $cuotas['fecha_probable_pago'],
                'orden_cuotas' => $cuotas['orden_cuotas'],
                'id_pago' => $pago->id_pago,
            ]);
        }

        // La orden deja de estar PENDIENTE apenas tiene su cronograma: "PENDIENTE" es "todavia no
        // se definio cuando se paga", y eso ya se resolvio. EN_PROCESO es el estado del catalogo
        // que existia para esto y nunca se usaba (el comentario decia "el circuito nuevo no lo
        // produce" -- resulta que si correspondia, solo que nadie lo estaba seteando). Sin esto
        // la orden quedaba viendose PENDIENTE para siempre aunque ya tuviera boleta, y el boton
        // "Confirmar OPA" invitaba a un segundo click que chocaba con "ya tiene un pago generado"
        // (hallado el 2026-09-05, 68 ordenes reales en ese estado -> ver
        // sql-backfill-estado-en-proceso.md). No se toca si la orden ya esta en otro estado (por
        // ejemplo, si esto se llama sobre una orden ya PAGADA por error, no la hace retroceder).
        TesOrdenPagoEntity::where('id_orden_pago', $params['id_orden_pago'])
            ->where('id_estado_orden_pago', TestOrdenPagoRepository::ESTADO_OPA_PENDIENTE)
            ->update(['id_estado_orden_pago' => TestOrdenPagoRepository::ESTADO_OPA_EN_PROCESO]);

        return $pago;
    }

    /** Banco emisor a partir de la cuenta bancaria del pago. Null si no se informó cuenta. */
    private function bancoDeCuenta($idCuenta): ?int
    {
        if (empty($idCuenta)) {
            return null;
        }

        return \App\Models\Tesoreria\TesCuentasBancariasEntity::where('id_cuenta_bancaria', $idCuenta)
            ->value('id_entidad_bancaria');
    }

    public function findByAsignarCodigoVerificacion($id, $codigo)
    {
        $pago = TesPagoEntity::find($id);
        $pago->num_pago = $codigo;
        $pago->update();
        return $pago;
    }

    public function findByListPagosBetween($desde, $hasta)
    {
        return TesPagoEntity::with(['estado', 'cuenta', 'formaPago', 'opa.proveedor', 'opa.factura.razonSocial', 'comprobantes'])
            ->whereBetween(DB::raw('DATE(fecha_probable_pago)'), [$desde, $hasta])
            ->orderBy('id_estado_orden_pago', 'asc')
            ->orderBy('fecha_probable_pago')
            ->get();
    }

    public function findByListPagosFiltroPrincipal($params)
    {
        $jquery = "";
        $tipoRelacion = $params->tipo === 'PROVEEDOR' ? 'proveedor' : 'prestador';

        $jquery = TesPagoEntity::with([
            'estado',
            'cuenta',
            'formaPago',
            "opa.$tipoRelacion",
            "opa.$tipoRelacion.datosBancarios",
            //'opa.factura.razonSocial',
            'opa.opadetalle.detallefc',
            'comprobantes',
            // Solo los abonos VIVOS: un eCheq anulado o rechazado no es un pago. Sin este filtro
            // el modal de Confirmar Pago seguía listando los eCheq que se habían dado de baja y
            // los sumaba como si fueran plata. (2026-09-07, OPA-4284)
            'pagosParciales' => fn($q) => $q->vivos(),
            'pagosParciales.formaPago',
            // La cuenta de origen es del abono desde 2026_09_06_100000: el modal de Confirmar
            // Pago la muestra en vez de volver a preguntarla.
            'pagosParciales.cuentaBancaria',
            'pagosParciales.bancoEmisor',
            // Para que el listado pueda mostrar los pagos ya cargados con su estado y a que cuota
            // corresponden: la fila mostraba solo el importe y no habia forma de ver si el eCheq
            // estaba emitido, acreditado o todavia sin numero. (2026-09-16)
            'pagosParciales.estadoInstrumento',
            'pagosParciales.fechaProbable',
            'fechaprobablepagos',
            'detalleopa.detallefc',
            'detalleopa.detallefc.razonSocial'
        ]);

        $this->aplicarFiltrosPrincipales($jquery, $params);

        // Orden: por la fecha en que se paga, de la más próxima a la más lejana. Es el orden de
        // trabajo — lo que vence primero, primero.
        //
        // Ordenaba por `tb_tes_pago.fecha_probable_pago`, que para las boletas del circuito nuevo
        // viene SIEMPRE en NULL: desde que el cronograma se define al crear la orden, las fechas
        // se escriben en `tb_tes_fecha_probable_pago` y esa columna quedó sin llenarse. Resultado:
        // el orden no ordenaba y lo recién cargado caía al fondo del listado, en la última página.
        // Reportado porque un anticipo recién pagado "no aparecía". (2026-09-25)
        //
        // Se toma la primera fecha del cronograma y, si la boleta no tiene, la columna vieja o la
        // fecha de registro — así ninguna queda sin criterio y ninguna se va al fondo por NULL.
        $jquery->orderByRaw(
            'COALESCE('
                . '(SELECT MIN(fp.fecha_probable_pago) FROM tb_tes_fecha_probable_pago fp'
                . '  WHERE fp.id_pago = tb_tes_pago.id_pago),'
                . ' tb_tes_pago.fecha_probable_pago,'
                . ' DATE(tb_tes_pago.fecha_registra)'
            . ') ASC'
        );

        $boletas = $jquery->get();

        $this->agregarMontoPagable($boletas);

        return $boletas;
    }

    /**
     * Los `id_pago` que muestra la grilla de Pagos con estos filtros, como subconsulta.
     *
     * Lo usa "Pagos a emitir" para que el Excel traiga exactamente lo que el operador está
     * filtrando en pantalla, con los mismos criterios y sin una copia de ellos que diverja.
     * (2026-10-23)
     */
    public function idsPagoFiltroPrincipal($params)
    {
        $jquery = TesPagoEntity::query()->select('tb_tes_pago.id_pago');
        $this->aplicarFiltrosPrincipales($jquery, $params);
        return $jquery;
    }

    /** Filtros de la grilla de Pagos (Prestador / Proveedor). `$params` es el Request. */
    private function aplicarFiltrosPrincipales($jquery, $params): void
    {
        $tipoRelacion = $params->tipo === 'PROVEEDOR' ? 'proveedor' : 'prestador';
        $tipoFactura = $params->tipo === 'PROVEEDOR' ? 'PROVEEDOR' : 'PRESTADOR';

        $jquery->where('tipo_factura', $tipoFactura);
        RazonesInactivas::filtrarPorOpa($jquery, 'tb_tes_pago.id_orden_pago');

        // Por nombre o por CUIT (antes solo nombre: el CUIT no encontraba nada). (2026-10-06)
        if (!empty($params->beneficiario)) {
            $texto = trim((string) $params->beneficiario);
            $cuit = preg_replace('/\D/', '', $texto);
            $jquery->whereHas("opa.$tipoRelacion", function ($query) use ($texto, $cuit) {
                $query->where(function ($q) use ($texto, $cuit) {
                    $q->where('razon_social', 'like', '%' . $texto . '%')
                        ->orWhere('nombre_fantasia', 'like', '%' . $texto . '%');
                    if (strlen($cuit) >= 5) {
                        $q->orWhere('cuit', 'like', '%' . $cuit . '%');
                    }
                });
            });
        }

        // Fechas del cronograma: cada extremo por separado, y NO se aplican si se busca una orden
        // o factura puntual. La pantalla trae por defecto -3 semanas / +1 mes, y una boleta vieja
        // "no aparecía" buscándola por su número. (2026-10-06)
        $buscaPuntual = !empty($params->numero_opa) || !empty($params->numero);
        if (!$buscaPuntual && (!empty($params->desde) || !empty($params->hasta))) {
            $jquery->whereHas('fechaprobablepagos', function ($query) use ($params) {
                if (!empty($params->desde)) {
                    $query->whereDate('fecha_probable_pago', '>=', $params->desde);
                }
                if (!empty($params->hasta)) {
                    $query->whereDate('fecha_probable_pago', '<=', $params->hasta);
                }
            });
        }

        /*  if (!is_null($params->monto_desde) && !is_null($params->monto_hasta)) {
            $jquery->whereBetween('monto_pago', [$params->monto_desde, $params->monto_hasta]);
        } */

        // Dos bugs juntos, arreglados el 2026-09-04:
        //  1. filtraba con `$params->numero` (el N° de FACTURA) sobre la columna del N° de OPA,
        //     asi que buscar por orden nunca encontraba nada;
        //  2. `!is_null('')` es true, y el front manda '' cuando el campo esta vacio -> la
        //     pantalla quedaba en CERO pagos salvo que se tipeara algo.
        // Se usa LIKE y se limpia el prefijo porque el usuario tipea indistinto "OPA-1435",
        // "1435" o "opa 1435".
        if (!empty($params->numero_opa)) {
            $texto = $params->numero_opa;

            if (preg_match('/\d/', (string) $texto)) {
                $jquery->whereHas('opa', function ($query) use ($texto) {
                    // Formato viejo y nuevo (OPA-AAAAMMDD-consecutivo), o solo la fecha:
                    // ver NumeroOpa.
                    NumeroOpa::filtrar($query, $texto);
                });
            }
        }

        if (!empty($params->estado)) {
            $jquery->where('id_estado_orden_pago', $params->estado);
        }

        if ($params->pago_urgente == '1') {
            $jquery->where('pago_emergencia', $params->pago_urgente);
        }

        // Razón social: la de las facturas o, si la orden no tiene (ANTICIPO), la propia de la
        // orden. Antes las boletas de anticipos desaparecían al filtrar. (2026-10-06)
        if (!empty($params->id_locatario)) {
            $jquery->where(function ($w) use ($params) {
                $w->whereHas('detalleopa.detallefc', function ($query) use ($params) {
                    $query->where('id_locatorio', $params->id_locatario);
                })->orWhereHas('opa', function ($o) use ($params) {
                    $o->where('id_razon', $params->id_locatario)->whereDoesntHave('opadetalle');
                });
            });
        }

        if (!empty($params->id_tipo_imputacion)) {
            $jquery->whereHas('detalleopa.detallefc', function ($query) use ($params) {
                $query->where('id_tipo_imputacion_sintetizada', $params->id_tipo_imputacion);
            });
        }

        // Mismo caso: con '' filtraba por numero de factura vacio y dejaba la lista en cero.
        if (!empty($params->numero)) {
            $jquery->whereHas('detalleopa.detallefc', function ($query) use ($params) {
                $query->where('numero', $params->numero);
            });
        }

        if (!is_null($params->id_tipo) && $params->id_tipo !== '') {
            $jquery->whereHas('detalleopa.detallefc', function ($query) use ($params) {
                $query->where('id_tipo_factura', '=', (int) $params->id_tipo);
            });
        }

        // Período de las FACTURAS (desde/hasta, `AAAA-MM`): trae las órdenes que tienen al menos
        // una factura en el rango. `periodo` es varchar(7) con ese formato en alba3 y osv2 (todas
        // las filas), así que se compara como texto. Un anticipo no tiene facturas y queda afuera
        // al usar este filtro. Lo pidió Pagos el 2026-10-26.
        $periodoDesde = preg_match('/^\d{4}-\d{2}$/', (string) $params->periodo_desde) ? $params->periodo_desde : null;
        $periodoHasta = preg_match('/^\d{4}-\d{2}$/', (string) $params->periodo_hasta) ? $params->periodo_hasta : null;
        if ($periodoDesde || $periodoHasta) {
            $jquery->whereHas('detalleopa.detallefc', function ($query) use ($periodoDesde, $periodoHasta) {
                if ($periodoDesde) {
                    $query->where('periodo', '>=', $periodoDesde);
                }
                if ($periodoHasta) {
                    $query->where('periodo', '<=', $periodoHasta);
                }
            });
        }
    }

    /**
     * Agrega `monto_pagable` a cada boleta: lo que realmente hay que pagarle al beneficiario.
     *
     * Es el mismo criterio que `montoPagableOpa()` y que el freno de sobrepago — por cada factura
     * imputada, `min(monto_aplicado, neto - debito)` — resuelto en una sola consulta agrupada.
     *
     * El modal de Confirmar Pago lo necesita para proponer el monto a pagar. Lo calculaba solo,
     * como `monto_orden_pago - debito`, y eso falla por dos lados: la cabecera puede estar
     * desincronizada con lo realmente imputado (la OPA-1206 dice $2.266.110,16 cuando sus facturas
     * suman $2.214.425,55), y no aplica el tope por factura. El resultado era proponer un importe
     * que el backend despues rechazaba por pasarse. (2026-09-09)
     */
    private function agregarMontoPagable($boletas): void
    {
        $idsOpa = collect($boletas)->pluck('id_orden_pago')->filter()->unique()->values();

        if ($idsOpa->isEmpty()) {
            return;
        }

        $pagables = DB::table('tb_tes_opa_factura as pf')
            ->join('tb_facturacion_datos as f', 'f.id_factura', '=', 'pf.id_factura')
            ->whereIn('pf.id_orden_pago', $idsOpa)
            ->groupBy('pf.id_orden_pago')
            ->select('pf.id_orden_pago', DB::raw(
                'SUM(LEAST(pf.monto_aplicado, GREATEST(0, f.total_neto - COALESCE(f.total_debitado_liquidacion, 0)))) AS pagable'
            ))
            ->pluck('pagable', 'pf.id_orden_pago');

        foreach ($boletas as $boleta) {
            $pagable = (float) ($pagables[$boleta->id_orden_pago] ?? 0);

            // Una orden sin facturas imputadas (un ANTICIPO) no tiene debito que descontar: su
            // tope es su propio monto. Mismo criterio que `topeDeOpa()`.
            if ($pagable <= 0) {
                $pagable = (float) $boleta->monto_opa;
            }

            $boleta->monto_pagable = round($pagable, 2);
        }
    }

    /**
     * Abonos de una boleta que representan plata que efectivamente sale.
     *
     * Excluye RECHAZADOS (5) y ANULADOS (6): esa plata no salió o volvió, así que no corresponde
     * debitarla de ninguna cuenta. Mismo criterio que el freno de sobrepago de
     * `emitirPagoDeFecha()`.
     */
    public function findByPagosParcialesVivos($idPago)
    {
        return TesPagosParciales::where('id_pago', $idPago)
            ->where(function ($q) {
                $q->whereNull('id_estado_instrumento')
                    ->orWhereNotIn('id_estado_instrumento', [
                        TesInstrumentoPagoRepository::RECHAZADO,
                        TesInstrumentoPagoRepository::ANULADO,
                    ]);
            })
            ->get();
    }

    /**
     * Normaliza una fecha a 'Y-m-d' para poder compararla con el cronograma.
     *
     * El front manda a veces '2026-09-05' y a veces '2026-09-05 00:00:00'; el cronograma guarda
     * `date`. Sin normalizar, la comparación de strings falla y el pago parece no pertenecer a
     * ninguna fecha planificada.
     */
    private function soloFecha($valor): ?string
    {
        if (empty($valor)) {
            return null;
        }

        try {
            return \Carbon\Carbon::parse($valor)->toDateString();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Cuenta de origen que viene en una fila del modal, normalizada.
     *
     * El front manda '' cuando el select quedó sin elegir, y la columna es int: MySQL rechaza el
     * string vacío con "1366 Incorrect integer value".
     */
    private function cuentaDeLaFila($fila): ?int
    {
        $valor = $fila->id_cuenta_bancaria ?? null;

        return ($valor === '' || is_null($valor)) ? null : (int) $valor;
    }

    /**
     * Un pago CERRADO ya movió plata o contabilidad y no se edita ni se quita desde el modal.
     *
     * - `fecha_ejecucion`: se subió su comprobante (circuito desde 2026-10-28).
     * - `fecha_confirmado_en_pago` / `fecha_confirma_pago`: se asentó al confirmar con el circuito
     *   anterior, o el banco ya lo acreditó. Hasta que la fase 3 revierta los que no tienen
     *   comprobante, tienen asiento y débito vivos.
     */
    public static function abonoCerrado($abono): bool
    {
        return !is_null($abono->fecha_ejecucion)
            || !is_null($abono->fecha_confirmado_en_pago)
            || !is_null($abono->fecha_confirma_pago);
    }

    /** Cheque físico sin número: corta. El número está impreso en la chequera. (2026-10-29) */
    private static function exigirNumeroDeCheque($idFormaPago, $numero): void
    {
        if ((int) $idFormaPago === TesInstrumentoPagoRepository::FORMA_PAGO_CHEQUE
            && trim((string) $numero) === '') {
            throw new \Exception('Falta el número del cheque: cargá el N° que figura en la chequera.');
        }
    }

    /**
     * Reemplaza el número de un eCheq (provisorio → real, o corrección) si la fila trae uno
     * distinto. No reasienta: el número no aparece en ninguna línea contable.
     */
    private function actualizarNumeroDeEcheq(TesPagosParciales $abono, $fila, TesInstrumentoPagoRepository $instrumentos): void
    {
        if ((int) $abono->id_forma_pago !== TesInstrumentoPagoRepository::FORMA_PAGO_ECHEQ) {
            return;
        }

        $numeroNuevo = trim((string) ($fila->numero_echeq ?? ''));

        if ($numeroNuevo === '' || $numeroNuevo === (string) $abono->numero_echeq) {
            return;
        }

        $instrumentos->exigirNumeroLibre(
            $numeroNuevo,
            $abono->id_forma_pago,
            $abono->id_cuenta_bancaria,
            $abono->id_pago_parcial
        );

        $abono->numero_echeq = $numeroNuevo;
        // `num_cheque` en sincronía: es la que leen las pantallas viejas y el comprobante.
        $abono->num_cheque = $numeroNuevo;
        $abono->numero_provisorio = false;
    }

    public function findByConfirmarPago($params)
    {

        $pagosparciales = 0;
        $pago = TesPagoEntity::find($params->id_pago);

        // Las guardas del instrumento (tope de sobrepago, razón social de la cuenta) viven en su
        // repositorio y se comparten: los dos caminos que crean abonos tienen que validar igual.
        $instrumentos = new TesInstrumentoPagoRepository();
        $opaRepo = new TestOrdenPagoRepository();

        // Fechas del cronograma de esta boleta. $fechasBoleta queda indexado por
        // id_fecha_probable (clave real y única); $plan es un índice AUXILIAR por fecha, para el
        // camino viejo que solo manda la fecha como string.
        //
        // ⚠️ `$plan` no sirve como única fuente: dos cuotas del cronograma pueden caer el MISMO
        // día (pasa en la práctica — ver OPA-4417, cuotas 2 y 3 ambas el 2026-09-18), y un
        // `pluck()` indexado por fecha colapsa esos duplicados a una sola entrada (la última que
        // recorra). Antes esta era la ÚNICA forma de resolver la fecha, así que con un cronograma
        // así el sistema no podía distinguir a cuál de las dos cuotas se refería el usuario, ni
        // garantizar cuál quedaba libre. Ahora el front manda `id_fecha_probable` explícito
        // cuando lo sabe (lo eligió de un desplegable ya filtrado a fechas libres, con la fecha
        // como clave única); `$plan` queda de respaldo para pagos que solo traen la fecha como
        // texto libre (el circuito viejo: 292 de 302 abonos en Alba están así). (2026-09-11)
        //
        // ⚠️ Los abonos que nacían acá NO guardaban `id_fecha_probable`: quedaban sueltos del
        // cronograma. Por eso no ocupaban ninguna fecha y nada impedía cargar una transferencia
        // en la misma fecha en que ya había un eCheq emitido — el circuito de eCheq sí lo
        // bloquea (`emitirPagoDeFecha`), pero este camino se lo saltaba entero.
        // (2026-09-08, reportado sobre la OPA-4284)
        $fechasBoleta = DB::table('tb_tes_fecha_probable_pago')
            ->where('id_pago', $pago->id_pago)
            ->get(['id_fecha_probable', 'fecha_probable_pago'])
            ->keyBy('id_fecha_probable');

        $plan = $fechasBoleta->pluck('id_fecha_probable', 'fecha_probable_pago');

        // ═══ "Quitar" un pago cargado (2026-10-28) ═══
        //
        // Cargar un pago es planificarlo: no mueve plata ni contabilidad hasta que se sube su
        // comprobante. Por eso un pago que el modal ya no manda se BORRA, siempre que no esté
        // cerrado. Uno cerrado (ejecutado, o asentado con el circuito anterior) tiene asiento y
        // débito: borrarlo los dejaría colgados, así que se corta y se corrige anulándolo.
        $idsEnLista = collect($params->lista_pagos)
            ->pluck('id_pago_parcial')
            ->filter(fn($id) => !empty($id))
            ->map(fn($id) => (int) $id)
            ->all();

        $quitados = TesPagosParciales::where('id_pago', $pago->id_pago)
            ->vivos()
            ->whereNotIn('id_pago_parcial', $idsEnLista ?: [0])
            ->get();

        foreach ($quitados as $quitado) {
            if (self::abonoCerrado($quitado)) {
                throw new \Exception(sprintf(
                    'El pago de $%s ya tiene su comprobante (o su asiento) y no se puede quitar. '
                        . 'Para corregirlo hay que anularlo.',
                    number_format((float) $quitado->monto_pago, 2, ',', '.')
                ));
            }
            $quitado->delete();
        }

        $ocupadas = TesPagosParciales::where('id_pago', $pago->id_pago)
            ->whereNotNull('id_fecha_probable')
            ->vivos()
            ->pluck('id_pago_parcial', 'id_fecha_probable');

        foreach ($params->lista_pagos as $pagos) {
            if (empty($pagos->id_pago_parcial)) {
                // Se prefiere el id EXPLÍCITO que manda el front (elegido de un desplegable con
                // id como clave, sin ambigüedad). Se valida que pertenezca a esta boleta antes de
                // confiar en él — no se toma ciego lo que llega del cliente. Si no vino, o no es
                // de esta boleta, se cae al camino viejo por fecha.
                $idFechaExplicito = (int) ($pagos->id_fecha_probable ?? 0);

                if ($idFechaExplicito > 0 && $fechasBoleta->has($idFechaExplicito)) {
                    $idFecha = $idFechaExplicito;
                } else {
                    // La fecha elegida se resuelve contra el cronograma. Si no coincide con
                    // ninguna fecha planificada queda en null: es un pago libre del circuito
                    // viejo, y así seguía funcionando antes.
                    $fechaElegida = $this->soloFecha($pagos->fecha_confirma_pago);
                    $idFecha = $fechaElegida ? ($plan[$fechaElegida] ?? null) : null;
                }

                if (!is_null($idFecha) && isset($ocupadas[$idFecha])) {
                    // La fecha para el mensaje sale del CRONOGRAMA por `$idFecha`, no de
                    // `$fechaElegida`: esa variable solo se define en el camino viejo (por
                    // fecha) y quedaba indefinida —con warning— cuando el id vino explícito.
                    throw new \Exception(sprintf(
                        'La fecha %s ya tiene un pago cargado en esta orden (abono %s). '
                            . 'Cada fecha del cronograma admite un solo pago: elegí otra fecha, '
                            . 'o dá de baja el pago que ya está.',
                        $fechasBoleta[$idFecha]->fecha_probable_pago ?? '',
                        $ocupadas[$idFecha]
                    ));
                }

                // La cuenta de origen se guarda EN EL ABONO. Hasta el 2026-09-09 este create no
                // la incluía: los pagos que nacían acá quedaban con la cuenta en NULL y el retiro
                // de fondos caía de rebote a la cuenta de la boleta, así que dos transferencias de
                // bancos distintos se debitaban las dos de la misma. El modelo lo soportaba desde
                // 2026_09_06_100000; este camino no lo usaba.
                $idCuentaFila = $this->cuentaDeLaFila($pagos) ?? $this->cuentaDeLaFila($params);

                // Freno de sobrepago. Vive en TesInstrumentoPagoRepository y lo comparten los dos
                // caminos que crean abonos: hasta el 2026-09-12 solo lo aplicaba `emitirPagoDeFecha`
                // y este quedaba con la puerta abierta al mismo sobrepago que esa validación cerró.
                $limites = $instrumentos->validarTopeDeOpa(
                    $pago->id_orden_pago,
                    (float) $pagos->monto_pago,
                    null,
                    $opaRepo
                );

                // ═══ El pago con cheque/eCheq nace como INSTRUMENTO ═══
                //
                // Desde el 2026-09-12 el eCheq se emite acá y no en una pestaña aparte: la pantalla
                // de emisión pedía exactamente estos mismos tres datos (monto, forma de pago y
                // cuenta de origen), así que eran dos pantallas para un solo acto.
                $estadoInstrumento = TesInstrumentoPagoRepository::estadoInicialDeInstrumento(
                    $pagos->id_forma_pago
                );
                $esDiferido = !is_null($estadoInstrumento);

                // El cheque físico trae su número impreso: se conoce al escribirlo, así que es
                // obligatorio (el eCheq no: lo asigna el banco, por eso lleva provisorio). Sin esto
                // se cargaban cheques sin número, imposibles de identificar al debitarse.
                // (2026-10-29)
                self::exigirNumeroDeCheque($pagos->id_forma_pago, $pagos->num_cheque ?? null);

                if ($esDiferido) {
                    // La cuenta de origen tiene que ser de la razón social de la orden. Si el pago
                    // debita una cuenta de una razón y el asiento imputa la deuda en el plan de
                    // otra, quedan dos contabilidades descuadradas entre sí.
                    $instrumentos->validarCuentaDeRazonSocial(
                        $idCuentaFila,
                        $pago->id_orden_pago,
                        $opaRepo
                    );
                }

                // El numero no puede estar repetido. Reglas por forma: el eCheq es unico
                // global, el cheque lo es dentro de su chequera (= su cuenta). Sin esto un eCheq
                // repetido llegaba al indice UNIQUE y volvia como SQLSTATE 23000, y un cheque
                // repetido entraba sin aviso. (2026-09-16)
                // Cada forma trae su numero en su propia columna: el eCheq en `numero_echeq`,
                // el cheque en `num_cheque`. No alcanza con mirar `$esDiferido`, que es true para
                // las dos.
                $instrumentos->exigirNumeroLibre(
                    (int) $pagos->id_forma_pago === TesInstrumentoPagoRepository::FORMA_PAGO_ECHEQ
                        ? ($pagos->numero_echeq ?? null)
                        : ($pagos->num_cheque ?? null),
                    $pagos->id_forma_pago,
                    $idCuentaFila
                );

                $nuevo = TesPagosParciales::create([
                    'fecha_registra' => $this->fechaActual,
                    // ⚠️ Un instrumento NO nace cobrado: se entregó el documento, pero el banco
                    // todavía no lo debitó. `montoPagadoOpa()` cuenta por esta fecha, así que
                    // setearla acá haría que la orden figure PAGADA con plata que no salió. Se
                    // completa al acreditar (`marcarAcreditado`), que es cuando el banco debita.
                    //
                    // Una transferencia se paga el día que se CONFIRMA, no en la fecha de su cuota:
                    // la del front (`$pagos->fecha_confirma_pago`) es la del cronograma y se usa
                    // arriba solo para saber a qué cuota corresponde (queda en `id_fecha_probable`).
                    // Antes una transferencia confirmada hoy quedaba "pagada" el día de la cuota,
                    // con el asiento y el banco de hoy. (2026-10-06)
                    //
                    // ⚠️ Desde el 2026-10-28 NINGÚN pago nace confirmado: la fecha la pone la
                    // ejecución (subir el comprobante), con la fecha real del pago.
                    'fecha_confirma_pago' => null,
                    'id_forma_pago' => $pagos->id_forma_pago,
                    'monto_pago' => $pagos->monto_pago,
                    'monto_opa' => $pagos->monto_opa,
                    'num_cheque' => $pagos->num_cheque,
                    'id_usuario' => $this->user->cod_usuario,
                    'id_pago' => $pago->id_pago,
                    // El restante sale del cálculo del tope, no del front: es el mismo número
                    // contra el que se acaba de validar.
                    'monto_restante' => $limites['restante'],
                    'id_fecha_probable' => $idFecha,
                    'id_cuenta_bancaria' => $idCuentaFila,
                    'id_banco_emisor' => $this->bancoDeCuenta($idCuentaFila),
                    'id_estado_instrumento' => $estadoInstrumento,
                    // El numero del banco, si Pagos ya lo tiene al cargar el pago. Si no vino, mas
                    // abajo se le pone uno provisorio: la carga del pago no se frena por un dato
                    // que llega despues. (2026-09-15)
                    'numero_echeq' => $esDiferido ? ($pagos->numero_echeq ?? null) : null,
                    // Fecha de emisión = la cuota del cronograma que este pago cubre. El número
                    // del eCheq no se carga acá: lo asigna el banco y entra por *Sin número*.
                    'fecha_emision_echeq' => $esDiferido && !is_null($idFecha)
                        ? ($fechasBoleta[$idFecha]->fecha_probable_pago ?? null)
                        : null,
                    // `fecha_confirmado_en_pago` ya no se completa (2026-10-28): marcaba "asentado
                    // al confirmar" en el circuito anterior. Lo nuevo se cierra con `fecha_ejecucion`.
                ]);

                // Se hace DESPUES del insert porque el numero provisorio se arma con el id del
                // abono: asi es unico por construccion y no puede chocar contra el indice UNIQUE
                // de `numero_echeq`.
                if ($esDiferido) {
                    TesInstrumentoPagoRepository::asignarNumeroProvisorio($nuevo);
                }

                $pagosparciales += (float) $pagos->monto_pago;

                if (!is_null($idFecha)) {
                    $ocupadas[$idFecha] = $nuevo->id_pago_parcial;
                }
            }else{
                $query = TesPagosParciales::find($pagos->id_pago_parcial);

                // ═══ Editar un pago cargado (2026-10-28) ═══
                //
                // Mientras no se ejecuta (sin comprobante), un pago es planificación: se le puede
                // cambiar todo —forma, cuenta, monto, número— porque no hay débito ni asiento que
                // corregir. Lo pidió Pagos: al cargar la orden muchas veces no se sabe todavía con
                // qué se va a pagar.
                //
                // Un pago CERRADO (ejecutado, o asentado con el circuito anterior) no se toca: el
                // front manda la lista completa, así que se lo saltea sin cortar. La única excepción
                // es el número del eCheq de uno asentado pero sin comprobante (circuito anterior),
                // que hace falta para poder subirle el comprobante y no aparece en ningún asiento.
                if (self::abonoCerrado($query)) {
                    if (is_null($query->fecha_ejecucion)) {
                        $this->actualizarNumeroDeEcheq($query, $pagos, $instrumentos);
                        $query->update();
                    }

                    $pagosparciales += (float) $query->monto_pago;
                    continue;
                }

                $formaNueva = (int) ($pagos->id_forma_pago ?? $query->id_forma_pago);
                $cuentaFila = $this->cuentaDeLaFila($pagos) ?? $query->id_cuenta_bancaria;
                $montoNuevo = (float) ($pagos->monto_pago ?? $query->monto_pago);

                // Mismas guardas que al cargarlo: razón social de la cuenta, tope de la orden (sin
                // contarse a sí mismo) y número único.
                if (TesInstrumentoPagoRepository::esFormaDiferida($formaNueva)) {
                    $instrumentos->validarCuentaDeRazonSocial($cuentaFila, $pago->id_orden_pago, $opaRepo);
                }
                $limites = $instrumentos->validarTopeDeOpa(
                    $pago->id_orden_pago,
                    $montoNuevo,
                    $query->id_pago_parcial,
                    $opaRepo
                );

                $esEcheqNuevo = $formaNueva === TesInstrumentoPagoRepository::FORMA_PAGO_ECHEQ;
                $numeroFila = trim((string) ($esEcheqNuevo ? ($pagos->numero_echeq ?? '') : ($pagos->num_cheque ?? '')));

                self::exigirNumeroDeCheque($formaNueva, $numeroFila);

                $instrumentos->exigirNumeroLibre(
                    $numeroFila !== '' ? $numeroFila : null,
                    $formaNueva,
                    $cuentaFila,
                    $query->id_pago_parcial
                );

                // Cambio de forma: el ciclo del instrumento sigue a la forma nueva. Antes este
                // camino cambiaba solo la columna y dejaba un eCheq sin ciclo ni número (así nació
                // el abono 524).
                if ($formaNueva !== (int) $query->id_forma_pago) {
                    $query->id_forma_pago = $formaNueva;
                    $query->id_estado_instrumento = TesInstrumentoPagoRepository::estadoInicialDeInstrumento($formaNueva);

                    if (!$esEcheqNuevo) {
                        $query->numero_echeq = null;
                        $query->numero_provisorio = false;
                    }
                }

                if ($esEcheqNuevo) {
                    if ($numeroFila !== '' && $numeroFila !== (string) $query->numero_echeq) {
                        $query->numero_echeq = $numeroFila;
                        $query->num_cheque = $numeroFila;
                        $query->numero_provisorio = false;
                    }
                } else {
                    $query->num_cheque = $numeroFila !== '' ? $numeroFila : null;
                }

                $query->id_cuenta_bancaria = $cuentaFila;
                $query->id_banco_emisor    = $this->bancoDeCuenta($cuentaFila);
                $query->monto_pago         = $montoNuevo;
                $query->monto_opa          = $pagos->monto_opa ?? $query->monto_opa;
                $query->monto_restante     = $limites['restante'];
                $query->fecha_registra     = $this->fechaActual;
                $query->id_usuario         = $this->user->cod_usuario;
                $query->update();

                // Pasó a eCheq sin número: lleva el provisorio, igual que al cargarlo.
                if ($esEcheqNuevo) {
                    TesInstrumentoPagoRepository::asignarNumeroProvisorio($query);
                }

                $pagosparciales += $montoNuevo;
            }
        }
        // Se compara contra lo PAGABLE (imputado menos débito de liquidación), no contra
        // `$pago->monto_opa` — ese es el bruto que trajo la boleta al crearse, mismo problema que
        // se corrigió para el estado derivado de la OPA (ver montoPagableOpa). Comparación en
        // centavos: sumar floats de a uno arrastra error de redondeo y `==` nunca da exacto.
        //
        // ⚠️ Antes de este fix, `$estado` se calculaba y NUNCA se usaba: dos líneas más abajo
        // `id_estado_orden_pago` quedaba hardcodeado en 5 (PAGADO) sin importar cuánto se hubiera
        // pagado. Por eso el modal exigía "exactamente N abonos, uno por cada fecha planificada"
        // antes de dejar confirmar: era la única forma de garantizar que el 5 hardcodeado no
        // mintiera. Con el cálculo real acá, ya no hace falta esa restricción — se puede
        // confirmar un pago PARCIAL (menos abonos que fechas) y la boleta queda en 6, no en 5.
        // (2026-09-07)
        $pagable = (new TestOrdenPagoRepository())->montoPagableOpa($pago->id_orden_pago);

        if ($pagable <= 0) {
            $pagable = (float) $pago->monto_opa;
        }

        $aCentavos = fn($monto) => (int) round(((float) $monto) * 100);

        // Si el cronograma declara N fechas y ya se cargaron las N, los abonos TIENEN que cubrir
        // lo pagable. Un pago parcial es válido mientras falten fechas por cargar —ahí se sabe que
        // el resto viene después—, pero con todas las fechas usadas y la suma corta, la orden
        // quedaría en PAGO PARCIAL sin ninguna fecha libre donde cargar la diferencia: trabada,
        // y sin que nadie se entere hasta que alguien la busque. (2026-09-09)
        $fechasDelPlan = DB::table('tb_tes_fecha_probable_pago')
            ->where('id_pago', $pago->id_pago)
            ->count();

        $abonosCargados = count($params->lista_pagos);

        if (
            $fechasDelPlan > 0
            && $abonosCargados >= $fechasDelPlan
            && $aCentavos($pagosparciales) < $aCentavos($pagable)
        ) {
            $falta = $pagable - $pagosparciales;

            throw new \Exception(sprintf(
                'Los montos cargados no cubren lo que hay que pagar en esta orden. '
                    . 'A pagar: $%s. Cargado: $%s. Falta: $%s. '
                    . 'Ya se usaron las %d fecha(s) del cronograma, así que no queda ninguna libre '
                    . 'para la diferencia: corregí los importes, o agregá otra fecha de pago a la orden.',
                number_format($pagable, 2, ',', '.'),
                number_format($pagosparciales, 2, ',', '.'),
                number_format($falta, 2, ',', '.'),
                $fechasDelPlan
            ));
        }


        // El string vacío no es un id: la columna es int y MySQL lo rechaza con
        // "1366 Incorrect integer value". Llega vacío cuando la orden ya tiene sus pagos emitidos
        // y el modal no pide la cuenta (la define cada abono desde 2026_09_06_100000), o cuando
        // el campo quedó sin completar en el circuito viejo. (2026-09-06)
        // Cuenta a nivel BOLETA: desde el 2026-09-09 el modal ya no la pregunta —cada abono trae
        // la suya— así que acá suele venir vacía. Es informativa: la que vale para debitar es la
        // de cada abono.
        //
        // Si no viene, NO se pisa con null: eso borraría la cuenta de las 255 boletas que ya la
        // tienen, y es el valor al que cae de rebote el retiro de fondos de los abonos viejos que
        // no tienen cuenta propia. En su defecto se toma la del primer abono, para que ese
        // rebote siga teniendo a dónde caer.
        $cuentaDelRequest = $this->cuentaDeLaFila($params);

        if (!is_null($cuentaDelRequest)) {
            $pago->id_cuenta_bancaria = $cuentaDelRequest;
        } elseif (is_null($pago->id_cuenta_bancaria)) {
            $pago->id_cuenta_bancaria = collect($params->lista_pagos)
                ->map(fn($f) => $this->cuentaDeLaFila($f))
                ->filter()
                ->first();
        }
        $pago->fecha_confirma_pago = $this->fechaActual;
        $pago->id_forma_pago = 0;
        $pago->monto_pago = $params->anticipo == '1' ? $params->monto_anticipado : $params->monto_pago;
        // El estado de la boleta ya no se fija acá: lo deriva `recalcularEstadoOpa()` de lo
        // EJECUTADO (con comprobante), que corre después en el mismo request. (2026-10-28)
        $pago->anticipo = $params->anticipo;
        $pago->monto_anticipado = $params->monto_anticipado;
        $pago->num_cheque = $params->num_cheque;
        $pago->fecha_probable_pago = $params->fecha_probable_pago;
        $pago->observaciones = $params->observaciones;

        $pago->id_forma_cobro = is_numeric($params->id_forma_cobro) ? $params->id_forma_cobro : null;
        $pago->monto_cobro = $params->monto_cobro;
        $pago->fecha_confirma_cobro = $params->fecha_confirma_cobro;
        $pago->cuenta_bancaria = $params->cuenta_bancaria;
        $pago->imputacion_contable = $params->imputacion_contable;
        $pago->banco = $params->banco;

        $pago->update();

        // Confirmar ya no emite los eCheq (hasta el 2026-10-28 llamaba a
        // `emitirInstrumentosDeBoleta`): un eCheq se emite al EJECUTARSE, cuando se sube su
        // comprobante con el número real. Ver `ejecutarPagosConComprobante()`.

        return $pago;
    }

    /**
     * EJECUTA los pagos de una boleta cuya fecha ya tiene comprobante (2026-10-28).
     *
     * Es el momento en que un pago sale de verdad: hasta acá era planificación. Por cada pago
     * cargado, no cerrado, cuya fecha del cronograma tiene un comprobante vivo (o la boleta tiene
     * un comprobante sin fecha, el formato anterior al 2026-10-23):
     *
     * - `fecha_ejecucion` = fecha real del pago (la que se indicó junto al comprobante; si no
     *   vino, hoy).
     * - Pago directo (transferencia, efectivo…): además `fecha_confirma_pago` = esa fecha.
     * - eCheq: tiene que tener el número real del banco, y pasa a EMITIDO. Su `fecha_confirma_pago`
     *   la sigue poniendo la acreditación, que es cuando el banco lo debita.
     *
     * Devuelve los pagos ejecutados para que el llamador debite y asiente. No mueve plata ni
     * contabilidad por sí mismo.
     *
     * @param array $fechaRealPorFecha [id_fecha_probable|'sin' => 'Y-m-d']
     * @return array<int, array{abono: TesPagosParciales, fecha: string, diferido: bool}>
     */
    public function ejecutarPagosConComprobante($idPago, array $fechaRealPorFecha): array
    {
        $hoy = $this->fechaActual->toDateString();

        $cobertura = self::coberturaDeComprobantes($idPago);

        if (empty($cobertura)) {
            return [];
        }

        $hayComprobanteDeBoleta = in_array(null, $cobertura, true);
        $fechasConComprobante = [];
        foreach ($cobertura as $fechas) {
            foreach ((array) $fechas as $idFecha) {
                $fechasConComprobante[] = $idFecha;
            }
        }

        $ejecutados = [];

        $abonos = TesPagosParciales::where('id_pago', $idPago)->vivos()->get();

        foreach ($abonos as $abono) {
            if (self::abonoCerrado($abono)) {
                continue;
            }

            $idFecha = is_null($abono->id_fecha_probable) ? null : (int) $abono->id_fecha_probable;
            $tieneComprobante = $hayComprobanteDeBoleta
                || (!is_null($idFecha) && in_array($idFecha, $fechasConComprobante, true));

            if (!$tieneComprobante) {
                continue;
            }

            $fecha = $fechaRealPorFecha[$idFecha ?? 'sin'] ?? $fechaRealPorFecha['sin'] ?? $hoy;

            if ($fecha > $hoy) {
                throw new \Exception(
                    'La fecha del pago (' . date('d/m/Y', strtotime($fecha)) . ') es posterior a hoy. '
                        . 'Indicá la fecha en que el pago salió del banco.'
                );
            }

            $esEcheq = (int) $abono->id_forma_pago === TesInstrumentoPagoRepository::FORMA_PAGO_ECHEQ;

            if ($esEcheq && (trim((string) $abono->numero_echeq) === '' || $abono->numero_provisorio)) {
                throw new \Exception(
                    'Cargá el número real del eCheq de $' . number_format((float) $abono->monto_pago, 2, ',', '.')
                        . ' antes de adjuntar el comprobante.'
                );
            }

            self::exigirNumeroDeCheque($abono->id_forma_pago, $abono->num_cheque);

            $diferido = !is_null($abono->id_estado_instrumento);

            $abono->fecha_ejecucion = $fecha;

            if ($diferido) {
                if (in_array((int) $abono->id_estado_instrumento, [
                    TesInstrumentoPagoRepository::BORRADOR,
                    TesInstrumentoPagoRepository::PENDIENTE_EMISION,
                ], true)) {
                    $abono->id_estado_instrumento = TesInstrumentoPagoRepository::EMITIDO;
                }
            } else {
                $abono->fecha_confirma_pago = $fecha;
            }

            $abono->save();

            $ejecutados[] = ['abono' => $abono, 'fecha' => $fecha, 'diferido' => $diferido];
        }

        return $ejecutados;
    }

    /**
     * ¿Se puede quitar este comprobante? No si es el que dejó ejecutados pagos de su fecha: el
     * comprobante es la prueba de que salieron, y quitarlo dejaría débito y asiento sin respaldo.
     * Si la fecha tiene otro comprobante vivo, sí. (2026-10-28)
     */
    public function motivoQueImpideQuitarComprobante($idComprobante): ?string
    {
        $comprobante = TestDetalleComprobantesPagoEntity::find($idComprobante);

        if (is_null($comprobante)) {
            return null;
        }

        // Un comprobante puede cubrir varias fechas (R-00000661). Se puede quitar sólo si CADA
        // fecha suya con pagos ejecutados queda respaldada por otro comprobante vivo.
        $cobertura = self::coberturaDeComprobantes($comprobante->id_pago);
        // null = respalda toda la boleta (comprobante viejo); `??` lo confundiría con "nada".
        $mias = array_key_exists((int) $comprobante->id_comprobante, $cobertura)
            ? $cobertura[(int) $comprobante->id_comprobante]
            : [];
        unset($cobertura[(int) $comprobante->id_comprobante]);

        $otroCubre = function (?int $idFecha) use ($cobertura): bool {
            foreach ($cobertura as $fechas) {
                if (is_null($fechas) || (!is_null($idFecha) && in_array($idFecha, $fechas, true))) {
                    return true;
                }
            }
            return false;
        };

        $ejecutadas = TesPagosParciales::where('id_pago', $comprobante->id_pago)
            ->vivos()
            ->whereNotNull('fecha_ejecucion')
            ->when(!is_null($mias), fn($q) => $q->whereIn('id_fecha_probable', $mias ?: [0]))
            ->pluck('id_fecha_probable')
            ->map(fn($f) => is_null($f) ? null : (int) $f)
            ->unique();

        $ejecutados = $ejecutadas->contains(fn($idFecha) => !$otroCubre($idFecha));

        return $ejecutados
            ? 'Ese comprobante respalda pagos ya ejecutados (con su débito y su asiento), así que no '
                . 'se puede quitar. Para corregir el pago hay que anularlo.'
            : null;
    }

    /**
     * ¿Se puede reemplazar el archivo de este comprobante? Devuelve el comprobante o el motivo por
     * el que no. Sólo se cambia el archivo: el pago, su débito y su asiento no se tocan, así que no
     * hay más condiciones que el comprobante esté vivo y su pago no esté anulado. (R-00000665, 2026-11-12)
     *
     * @return array{0: ?TestDetalleComprobantesPagoEntity, 1: ?string}
     */
    public function comprobanteParaReemplazar($idComprobante): array
    {
        $comprobante = TestDetalleComprobantesPagoEntity::find($idComprobante);

        if (is_null($comprobante) || $comprobante->estado != '1') {
            return [null, 'El comprobante ya no existe. Actualizá la pantalla e intentá de nuevo.'];
        }

        $pago = TesPagoEntity::find($comprobante->id_pago);
        if (is_null($pago) || (int) $pago->id_estado_orden_pago === 3) {
            return [null, 'El pago de este comprobante está anulado.'];
        }

        return [$comprobante, null];
    }

    public function findByAnularPago($id_pago, $observacion)
    {
        $pago = TesPagoEntity::find($id_pago);
        $pago->motivo_rechazo = $observacion;
        $pago->id_estado_orden_pago = 3;
        $pago->fecha_rechazo = $this->fechaActual;
        $pago->update();
        return $pago;
    }

    public function findByUpdatePagoPorOpa($params, $idOpa)
    {
        $pago = TesPagoEntity::where('id_orden_pago', $idOpa)->first();
        $pago->fecha_probable_pago = $params->fecha_probable_pago;
        $pago->pago_emergencia = $params->pago_emergencia;
        $pago->update();
        return $pago;
    }

    public function findById($id)
    {
        return TesPagoEntity::find($id);
    }

    public function findBySumarDetallePagosAnticipados($idOpa)
    {
        return (float) TesPagoEntity::where('id_orden_pago', $idOpa)->sum('monto_anticipado');
    }

    public function findByListDetallePagosAnticipadosConfirmados($idOpa)
    {
        return TesPagoEntity::with(['formaPago', 'comprobantes'])
            ->where('id_orden_pago', $idOpa)
            ->where('id_estado_orden_pago', '5')
            ->get();
    }

    /** Tabla puente comprobante ↔ fechas del cronograma que respalda (R-00000661). */
    public const TABLA_COMPROBANTE_FECHA = 'tb_tes_comprobante_pago_fecha';

    /**
     * Guarda un comprobante y las fechas del cronograma que respalda.
     *
     * Un comprobante puede respaldar VARIAS fechas (R-00000661, 2026-11-20: una sola foto de dos
     * cheques). Cada fecha queda en `tb_tes_comprobante_pago_fecha`, que es la fuente de verdad.
     * `id_fecha_probable` de la cabecera se sigue llenando cuando es UNA sola fecha, por
     * compatibilidad; con varias queda NULL y manda el puente. Sin fechas (boleta sin
     * cronograma) el comprobante cubre toda la boleta, como antes.
     *
     * @param int[] $idsFecha
     */
    public function findByCargarComprobantePago($archivo, $idPago, $idsFecha = [])
    {
        $idsFecha = array_values(array_unique(array_map('intval', array_filter((array) $idsFecha, fn($f) => !is_null($f) && $f !== ''))));

        $comprobante = TestDetalleComprobantesPagoEntity::create([
            'id_pago' => $idPago,
            'id_fecha_probable' => count($idsFecha) === 1 ? $idsFecha[0] : null,
            'nombre_archivo' => $archivo,
            'fecha_registra' => $this->fechaActual,
            'cod_usuario_registra' => $this->user->cod_usuario,
            'estado' => '1'
        ]);

        foreach ($idsFecha as $idFecha) {
            DB::table(self::TABLA_COMPROBANTE_FECHA)->insert([
                'id_comprobante' => $comprobante->id_comprobante,
                'id_fecha_probable' => $idFecha,
                'estado' => 1,
                'fecha_registra' => $this->fechaActual,
                'cod_usuario_registra' => $this->user->cod_usuario,
            ]);
        }

        return $comprobante;
    }

    /**
     * Qué fechas respalda cada comprobante VIVO de la boleta: `[id_comprobante => int[]|null]`.
     * `null` = toda la boleta (comprobante viejo o de una boleta sin cronograma).
     *
     * - Con filas en el puente: las vigentes. Las dadas de baja (al anular el pago de esa fecha)
     *   quedan como historia pero ya no respaldan nada.
     * - Sin filas: la columna `id_fecha_probable` (formato 2026-10-23 a 2026-11-20); si es NULL,
     *   toda la boleta. Así funciona igual aunque el puente no se haya poblado.
     */
    public static function coberturaDeComprobantes($idPago): array
    {
        $comprobantes = DB::table('tb_test_pago_detalle_comprobantes')
            ->where('id_pago', $idPago)
            ->where('estado', '1')
            ->get(['id_comprobante', 'id_fecha_probable']);

        if ($comprobantes->isEmpty()) {
            return [];
        }

        $filas = DB::table(self::TABLA_COMPROBANTE_FECHA)
            ->whereIn('id_comprobante', $comprobantes->pluck('id_comprobante'))
            ->get(['id_comprobante', 'id_fecha_probable', 'estado'])
            ->groupBy('id_comprobante');

        $cobertura = [];
        foreach ($comprobantes as $c) {
            $mias = $filas->get($c->id_comprobante);
            if ($mias && $mias->isNotEmpty()) {
                $cobertura[(int) $c->id_comprobante] = $mias->where('estado', 1)
                    ->pluck('id_fecha_probable')->map(fn($f) => (int) $f)->values()->all();
            } else {
                $cobertura[(int) $c->id_comprobante] = is_null($c->id_fecha_probable) ? null : [(int) $c->id_fecha_probable];
            }
        }

        return $cobertura;
    }

    /**
     * Condición SQL "el comprobante `$aliasComp` respalda la fecha `$colFecha`", con el mismo
     * criterio que `coberturaDeComprobantes()`. Para el Excel de "Pagos a emitir".
     */
    public static function whereComprobanteCubreFecha($query, string $aliasComp, string $colFecha)
    {
        $tabla = self::TABLA_COMPROBANTE_FECHA;

        return $query->where(fn($q) => $q
            ->whereExists(fn($x) => $x->select(DB::raw(1))
                ->from("{$tabla} as cf")
                ->whereColumn('cf.id_comprobante', "{$aliasComp}.id_comprobante")
                ->whereColumn('cf.id_fecha_probable', $colFecha)
                ->where('cf.estado', 1))
            ->orWhere(fn($sin) => $sin
                ->whereNotExists(fn($x) => $x->select(DB::raw(1))
                    ->from("{$tabla} as cf2")
                    ->whereColumn('cf2.id_comprobante', "{$aliasComp}.id_comprobante"))
                ->where(fn($col) => $col->whereNull("{$aliasComp}.id_fecha_probable")
                    ->orWhereColumn("{$aliasComp}.id_fecha_probable", $colFecha))));
    }

    /**
     * Fechas vigentes de un comprobante, para copiarlas al reemplazar su archivo. `[]` = cubre
     * toda la boleta.
     *
     * @return int[]
     */
    public function fechasDeComprobante($idComprobante): array
    {
        $comprobante = TestDetalleComprobantesPagoEntity::find($idComprobante);
        if (is_null($comprobante)) {
            return [];
        }
        $cobertura = self::coberturaDeComprobantes($comprobante->id_pago);
        return $cobertura[(int) $idComprobante] ?? [];
    }

    /**
     * A qué fechas del cronograma va cada comprobante que se está subiendo, o el motivo por el que
     * no se puede adjuntar. Devuelve `[ [int[], ...], null ]` (una lista de fechas por archivo;
     * vacía = boleta sin cronograma) o `[ null, 'mensaje' ]`.
     *
     * El comprobante es lo que EJECUTA los pagos de sus fechas (débito y asiento, 2026-10-28) y los
     * saca de "Pagos a emitir", así que no se acepta a ciegas:
     *
     * - **Cada archivo dice qué fechas respalda: una o varias** (R-00000661, 2026-11-20; antes era
     *   una sola). Si la boleta tiene una sola fecha y no se dijo, es esa. Si tiene varias y no se
     *   marcó ninguna, se corta: asumir "todas" ejecutaría pagos que todavía no salieron.
     *   Una boleta sin cronograma (anticipo, circuito viejo) guarda el comprobante sin fecha.
     * - **Cada fecha tiene que ser de esta boleta y tener un pago cargado**, y cada eCheq su número
     *   real (no provisorio). Un comprobante sobre un eCheq sin número lo sacaría del Excel y
     *   quedaría un instrumento que nadie puede acreditar ni conciliar. La transferencia no lo
     *   necesita: el comprobante alcanza.
     *
     * Acepta por archivo un id suelto (front anterior) o una lista de ids.
     *
     * Se llama DESPUÉS de `findByConfirmarPago()` (que guarda los números cargados en el modal) y
     * ANTES de escribir los archivos en disco, que el rollback no borra.
     */
    public function fechasDeComprobantes($idPago, array $fechasPedidas, int $cantidad): array
    {
        $fechasBoleta = DB::table('tb_tes_fecha_probable_pago')
            ->where('id_pago', $idPago)
            ->pluck('id_fecha_probable')
            ->map(fn($id) => (int) $id)
            ->all();

        $resueltas = [];
        $aValidar = [];
        for ($i = 0; $i < $cantidad; $i++) {
            $pedidas = $fechasPedidas[$i] ?? [];
            $pedidas = is_array($pedidas) ? $pedidas : [$pedidas];
            $pedidas = array_values(array_unique(array_map('intval', array_filter($pedidas, fn($f) => !is_null($f) && $f !== '' && (int) $f > 0))));

            if (empty($fechasBoleta)) {
                $resueltas[] = [];
                $aValidar[] = null;
                continue;
            }
            if (empty($pedidas)) {
                if (count($fechasBoleta) !== 1) {
                    return [null, 'Marcá a qué fecha o fechas de pago corresponde cada comprobante.'];
                }
                $pedidas = [$fechasBoleta[0]];
            }
            foreach ($pedidas as $pedida) {
                if (!in_array($pedida, $fechasBoleta, true)) {
                    return [null, 'El comprobante está asignado a una fecha que no es de esta orden.'];
                }
                $aValidar[] = $pedida;
            }
            $resueltas[] = $pedidas;
        }

        foreach (array_unique($aValidar, SORT_REGULAR) as $idFecha) {
            $pagos = DB::table('tb_tes_pago_parcial')
                ->where('id_pago', $idPago)
                ->when(!is_null($idFecha), fn($q) => $q->where('id_fecha_probable', $idFecha))
                ->where(fn($w) => $w->whereNull('id_estado_instrumento')
                    ->orWhereNotIn('id_estado_instrumento', [TesInstrumentoPagoRepository::RECHAZADO, TesInstrumentoPagoRepository::ANULADO]))
                ->get(['id_forma_pago', 'numero_echeq', 'numero_provisorio', 'num_cheque']);

            $fecha = is_null($idFecha) ? null
                : DB::table('tb_tes_fecha_probable_pago')->where('id_fecha_probable', $idFecha)->value('fecha_probable_pago');
            $deLaFecha = $fecha ? ' del ' . date('d/m/Y', strtotime($fecha)) : '';

            if ($pagos->isEmpty()) {
                return [null, "La fecha{$deLaFecha} todavía no tiene un pago cargado: cargá el pago antes de adjuntar el comprobante."];
            }
            foreach ($pagos as $p) {
                $forma = (int) $p->id_forma_pago;
                if ($forma === TesInstrumentoPagoRepository::FORMA_PAGO_ECHEQ
                    && (trim((string) $p->numero_echeq) === '' || (int) $p->numero_provisorio === 1)) {
                    return [null, "Cargá el número real del eCheq{$deLaFecha} antes de adjuntar el comprobante."];
                }
                // La transferencia no necesita número: su comprobante del home banking ya es la
                // prueba de que salió (decidido con Pagos el 2026-10-23).
            }
        }

        return [$resueltas, null];
    }

    public function findByDeleteComprobantePago($idPago)
    {
        $archivo = TestDetalleComprobantesPagoEntity::findOrFail($idPago);
        $archivo->cod_usuario_elimina = $this->user->cod_usuario;
        $archivo->fecha_elimina = $this->fechaActual;
        $archivo->estado = '0';
        $archivo->update();
        return $archivo;
    }

    public function findByUpdateOpaPagoFacturaLiquidaciones($idOpa, $monto)
    {
        if (TesPagoEntity::where('id_orden_pago', $idOpa)->where('id_estado_orden_pago', '1')->exists()) {

            if (TesPagoEntity::where('id_orden_pago', $idOpa)->where('id_estado_orden_pago', '1')->where('anticipo', '0')->exists()) {
                DB::update("UPDATE tb_tes_pago SET monto_opa = ?, monto_pago = ? WHERE tipo_factura = 'PRESTADOR' AND id_orden_pago = ? ", [$monto, $monto, $idOpa]);
            } else {
                DB::update("UPDATE tb_tes_pago SET monto_opa = ? WHERE tipo_factura = 'PRESTADOR' AND id_orden_pago = ? ", [$monto, $idOpa]);
            }

            return true;
        }
        return false;
    }

    public function findByCrearCheque($cheque)
    {
        return TestChequesEntity::create([
            'id_cuenta_bancaria' => $cheque->id_cuenta_bancaria,
            'tipo_cheque' => 'TERCERO',
            'numero_cheque' => $cheque->num_cheque,
            'monto' => $cheque->monto_pago,
            'fecha_emision' => $cheque->fecha_confirma_pago,
            'fecha_vencimiento' => $cheque->fecha_confirma_pago,
            'tipo' => 'EMISION',
            'estado' => 'ACTIVO',
            'descripcion' => null,
            'archivo_adjunto' => null,
            'cod_usuario_registra' => $this->user->cod_usuario,
            'fecha_registra' => $this->fechaActual,
            'beneficiario' => $cheque->beneficiario,
            'numero_cheque_anterior' => null,
            'is_echeck' => 0,
            'id_chequera' => $cheque->id_chequera
        ]);
    }

    public function findByListTipoEstado()
    {
        return TesEstadoPagoEntity::get();
    }

    /**
     * Determina si es el primer pago del mes para un prestador específico
     * 
     * @param int $idPrestador ID del prestador
     * @param string $fecha Fecha del pago a verificar (Y-m-d o Carbon)
     * @return bool true si es el primer pago del mes, false si no
     */
    public function esPrimerPagoDelMes($idPrestador, $fecha)
    {
        try {
            $fechaPago = $fecha instanceof Carbon ? $fecha : Carbon::parse($fecha);

            $primerDiaMes = $fechaPago->copy()->startOfMonth()->toDateString();
            $ultimoDiaMes = $fechaPago->copy()->endOfMonth()->toDateString();

            // Obtener IDs de pagos del prestador en ese mes que tengan detalles confirmados
            $pagosDelPrestador = TesPagoEntity::whereHas('opa.prestador', function ($q) use ($idPrestador) {
                $q->where('cod_prestador', $idPrestador);
            })
                ->where('tipo_factura', 'PRESTADOR')
                ->pluck('id_pago');

            // Verificar si alguno de esos pagos ya tiene detalles con fecha_acreditacion en el mes
            $detallesEnElMes = TesPagoDetalleEntity::whereIn('id_pago', $pagosDelPrestador)
                ->whereBetween(DB::raw('DATE(fecha_acreditacion)'), [$primerDiaMes, $ultimoDiaMes])
                ->exists();

            return !$detallesEnElMes;

        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Determina si es el primer pago del mes basado en el ID del pago
     * 
     * @param int $idPago ID del pago a verificar
     * @return bool true si es el primer pago del mes, false si no
     */
    public function esPrimerPagoDelMesPorIdPago($idPago)
    {
        try {
            $pago = TesPagoEntity::with('opa.prestador')->find($idPago);

            if (!$pago || !$pago->opa || !$pago->opa->prestador) {
                return false;
            }

            return $this->esPrimerPagoDelMes($pago->opa->prestador->cod_prestador, Carbon::now());

        } catch (\Throwable $e) {
            return false;
        }
    }

        /**
     * Recalcula y actualiza el monto total pagado para un pago (sum de sus detalles)
     */
    public function recalcPagoTotal($idPago)
    {
        $total = (float) TesPagoDetalleEntity::where('id_pago', $idPago)
            ->selectRaw('SUM(monto) as total')
            ->value('total');

        $totalRetenido = (float) PagoRetencionesEntity::where('id_pago', $idPago)
            ->sum('monto');

        $pago = TesPagoEntity::find($idPago);
        if ($pago) {
            $pago->monto_total_pagado = round($total, 2);
            $pago->monto_total_retenido = round($totalRetenido, 2);
            $pago->update();
        }
        return $total;
    }

    /**
     * Recalcula el estado del pago a partir de sus detalles (monto pagado)
     * - Si suma == 0 => GENERADO (1)
     * - Si 0 < suma < monto_opa => EN PROCESO (2)
     * - Si suma >= monto_opa => CONFIRMADO (3)
     * Actualiza `monto_total_pagado` y `id_estado_pago`, y recalcula el estado de la OPA.
     */
    public function recalcPagoEstadoFromDetalles($idPago)
    {
        try {
            $sumDetalles = (float) TesPagoDetalleEntity::where('id_pago', $idPago)->sum('monto');
            $sumRetenciones = (float) PagoRetencionesEntity::where('id_pago', $idPago)->sum('monto');
            $pago = TesPagoEntity::find($idPago);
            if (!$pago) {
                return null;
            }

            $montoOpa = (float) ($pago->monto_opa ?? 0);

            $generadoId = $this->getPagoEstadoIdByName('GENERADO') ?? 1;
            $enProcesoId = $this->getPagoEstadoIdByName('EN PROCESO') ?? 2;
            $confirmadoId = $this->getPagoEstadoIdByName('CONFIRMADO') ?? 3;

            if (abs($sumDetalles) < 0.0001) {
                $nuevoEstado = $generadoId;
            } elseif ($sumDetalles + $sumRetenciones + 0.0001 >= $montoOpa) {
                $nuevoEstado = $confirmadoId;
            } else {
                $nuevoEstado = $enProcesoId;
            }

            $pago->monto_total_pagado = round($sumDetalles, 2);
            $pago->monto_total_retenido = round($sumRetenciones, 2);
            $pago->id_estado_pago = $nuevoEstado;
            $pago->update();

            // Recalcular estado de la OPA asociado al pago
            if (isset($pago->id_orden_pago)) {
                $this->recalcOpaTotalsAndState($pago->id_orden_pago);
            }

            return $pago;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Recalcula el total pagado de la OPA (sum de monto_total_pagado en tb_tes_pago)
     * y actualiza el estado de la OPA según la regla proporcionada.
     */
    public function recalcOpaTotalsAndState($idOpa)
    {
        // Nuevo comportamiento:
        // - total_pagado_confirmado = SUM(monto_total_pagado) WHERE id_estado_pago = CONFIRMADO
        // - si existen pagos EN PROCESO -> OPA = EN PROCESO
        // - si total = 0 -> PENDIENTE
        // - si 0 < total < monto_orden -> PARCIALMENTE PAGADA
        // - si total >= monto_orden -> PAGADA

        $opa = TesOrdenPagoEntity::find($idOpa);
        if (!$opa)
            return null;

        $montoOrden = (float) ($opa->monto_orden_pago ?? 0);

        $confirmadoId = $this->getPagoEstadoIdByName('CONFIRMADO') ?? 3;
        $enProcesoPagoId = $this->getPagoEstadoIdByName('EN PROCESO') ?? 2;

        $totalConfirmado = (float) TesPagoEntity::where('id_orden_pago', $idOpa)
            ->where('id_estado_pago', $confirmadoId)
            ->sum(DB::raw('monto_total_pagado + monto_total_retenido'));

        $existenEnProceso = TesPagoEntity::where('id_orden_pago', $idOpa)
            ->where('id_estado_pago', $enProcesoPagoId)
            ->exists();

        $pendienteId = $this->getEstadoIdByName('Pendiente') ?? 1;
        $enProcesoOpaId = $this->getEstadoIdByName('En Proceso') ?? 2;
        $parcialmentePagadaId = $this->getEstadoIdByName('Parcialmente Pagada') ?? $this->getEstadoIdByName('Parcial') ?? 3;
        $pagadaId = $this->getEstadoIdByName('Pagada') ?? 4;

        if ($existenEnProceso) {
            $nuevoEstado = $enProcesoOpaId;
        } elseif (abs($totalConfirmado) < 0.0001) {
            $nuevoEstado = $pendienteId;
        } elseif ($totalConfirmado > 0 && $totalConfirmado < $montoOrden) {
            $nuevoEstado = $parcialmentePagadaId;
        } else {
            $nuevoEstado = $pagadaId;
        }

        if (!is_null($nuevoEstado)) {
            $opa->id_estado_orden_pago = $nuevoEstado;
            $opa->update();
        }

        return [
            'total_pagado_confirmado' => $totalConfirmado,
            'monto_orden' => $montoOrden,
            'estado' => $nuevoEstado,
            'existen_pagos_en_proceso' => $existenEnProceso
        ];
    }

    private function getPagoEstadoIdByName($name)
    {
        if (empty($name))
            return null;
        $estado = TesEstadoPagoEntity::whereRaw('LOWER(descripcion_estado) = ?', [strtolower($name)])->first();
        return $estado ? $estado->id_estado_pago : null;
    }

    private function getEstadoIdByName($name)
    {
        if (empty($name))
            return null;
        $estado = TesEstadoOrdenPagoEntity::whereRaw('LOWER(descripcion_estado) = ?', [strtolower($name)])->first();
        return $estado ? $estado->id_estado_orden_pago : null;
    }

}
