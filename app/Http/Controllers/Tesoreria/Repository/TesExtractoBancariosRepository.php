<?php

namespace App\Http\Controllers\Tesoreria\Repository;

use App\Models\Tesoreria\TesConciliacionMatcheoEntity;
use App\Models\Tesoreria\TesEntidadesBancariasEntity;
use App\Models\Tesoreria\TesExtractosBancariosEntity;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class TesExtractoBancariosRepository
{

    private $user;
    private $fechaActual;

    public function __construct()
    {
        $this->user = Auth::user();
        $this->fechaActual = Carbon::now('America/Argentina/Buenos_Aires');
    }

    public function findByList($desde, $hasta, $idRazon = null, $idEntidadBancaria = null, $estado = null)
    {
        return $this->queryConDetalle()
            // Fechas opcionales: vacías = sin límite (con BETWEEN '' AND '' no traía nada).
            ->when($desde, fn ($q) => $q->whereDate('fecha', '>=', $desde))
            ->when($hasta, fn ($q) => $q->whereDate('fecha', '<=', $hasta))
            ->when($idRazon, fn ($q) => $q->where('id_razon', $idRazon))
            ->when($idEntidadBancaria, fn ($q) => $this->filtrarPorBanco($q, $idEntidadBancaria))
            ->when($estado, fn ($q) => $q->where('estado_conciliacion', $estado))
            ->orderByDesc('fecha')
            ->get()
            ->each(fn ($e) => $this->adjuntarAsientos($e));
    }

    /**
     * Filtra por banco: matchea tanto por la cuenta bancaria resuelta (id_entidad_bancaria)
     * como por el texto crudo de la columna "banco" del Excel, para no perder filas cuyo
     * banco no se pudo resolver a una cuenta propia.
     */
    private function filtrarPorBanco($query, $idEntidadBancaria)
    {
        $entidad = TesEntidadesBancariasEntity::find($idEntidadBancaria);

        return $query->where(function ($q) use ($idEntidadBancaria, $entidad) {
            $q->whereHas('cuentaBancaria', fn ($q2) => $q2->where('id_entidad_bancaria', $idEntidadBancaria));
            if ($entidad) {
                // La columna "banco" trae texto libre y corto (ej. "Frances"); el catálogo tiene
                // el nombre completo (ej. "BBVA (BANCO FRANCES)"). Se matchea en cualquier sentido.
                $q->orWhereRaw('? LIKE CONCAT("%", banco, "%")', [$entidad->descripcion_banco])
                  ->orWhere('banco', 'LIKE', '%' . $entidad->descripcion_banco . '%');
            }
        });
    }

    /**
     * Extractos puntuales por id, con el mismo detalle que findByList (para mostrar
     * el resultado de un import recién hecho sin otro viaje al listado general).
     */
    public function findByIds(array $ids)
    {
        return $this->queryConDetalle()
            ->whereIn('id_extracto', $ids)
            ->orderByDesc('fecha')
            ->get()
            ->each(fn ($e) => $this->adjuntarAsientos($e));
    }

    private function queryConDetalle()
    {
        return TesExtractosBancariosEntity::with([
            'cuentaBancaria.entidadBancaria',
            'razonSocial',
            'matcheos' => fn ($q) => $q->latest('id_matching'),
            'matcheos.movimiento.pago.opa.proveedor',
            'matcheos.movimiento.pago.opa.prestador',
            'matcheos.movimiento.operacion',
            'matcheos.movimiento.medio.orden.cliente', // cobros (R-00000689 E3)
            'matcheos.abono.pago.opa.proveedor',        // eCheq a acreditar (E4)
            'matcheos.abono.pago.opa.prestador',
        ]);
    }

    /**
     * Confirma o rechaza el match sugerido por el motor (o uno elegido a mano por el usuario).
     */
    public function findByConfirmarMatch($idExtracto, $aprobar, $idMovimientoInterno = null, $observaciones = null)
    {
        // Una sola transacción: confirmar un eCheq lo acredita (asiento + movimiento) y eso tiene
        // que quedar junto con la conciliación, o nada.
        return \Illuminate\Support\Facades\DB::transaction(function () use ($idExtracto, $aprobar, $idMovimientoInterno, $observaciones) {
            $extracto = TesExtractosBancariosEntity::lockForUpdate()->findOrFail($idExtracto);
            $matcheo = TesConciliacionMatcheoEntity::where('id_extracto_bancario', $idExtracto)
                ->latest('id_matching')
                ->first();

            if (!$matcheo) {
                $matcheo = new TesConciliacionMatcheoEntity(['id_extracto_bancario' => $idExtracto]);
            }

            // Un registro bancario (E5) tiene asiento y movimiento propios: no se desconcilia a secas.
            if ($matcheo->tipo_origen_interno === TesRegistroExtractoRepository::ORIGEN && $matcheo->estado) {
                throw new \Exception('Esta línea se registró con asiento propio. Para deshacerla usá "Anular registro".');
            }

            // Una línea conciliada no se vuelve a confirmar (R-00000722 p.2): sólo se consulta o se
            // deshace (aprobar = false) y recién ahí se concilia de nuevo.
            if ($aprobar && str_starts_with((string) $extracto->estado_conciliacion, 'CONCILIADO')) {
                throw new \Exception('La línea ya está conciliada. Para cambiarla, primero deshacé la conciliación.');
            }

            if ($idMovimientoInterno) {
                $matcheo->id_movimiento_interno = $idMovimientoInterno; // el usuario eligió un candidato distinto al sugerido
                $matcheo->id_pago_parcial = null;
            }

            $matching = app(TesConciliacionMatchingRepository::class);

            // eCheq emitido sugerido: confirmar lo acredita con la fecha del extracto (R-00000689 P1).
            if ($aprobar && $matcheo->id_pago_parcial && !$matcheo->id_movimiento_interno) {
                $matcheo->id_movimiento_interno = $matching->acreditarDesdeExtracto($extracto, $matcheo->id_pago_parcial);
            }

            // El movimiento puede venir elegido a mano: misma cuenta (⇒ misma razón), mismo sentido y
            // no conciliado contra otra línea.
            if ($aprobar && $matcheo->id_movimiento_interno) {
                $matching->validarParaConfirmar($extracto, $matcheo->id_movimiento_interno, $extracto->id_extracto);
            }

            // Sin movimiento no se concilia: el "conciliado sin contraparte" cerraba la línea sin asiento
            // ni movimiento y el saldo quedaba distinto del banco. Se quitó a pedido del cliente
            // (2026-11-27): lo que no nació en Tesorería se concilia con "Registrar con asiento".
            if ($aprobar && !$matcheo->id_movimiento_interno) {
                throw new \Exception('Para conciliar la línea hace falta un movimiento de Tesorería. Si no nació en Tesorería (comisión, impuesto, traspaso…), usá "Registrar con asiento".');
            }

            // Deshacer una línea de un grupo (R-00000722 p.12) deshace el grupo entero: si no, el
            // movimiento quedaría cubierto a medias y la suma ya no cerraría.
            if (!$aprobar && $matcheo->estado && $matcheo->id_movimiento_interno) {
                $otras = TesConciliacionMatcheoEntity::where('estado', 1)
                    ->where('id_movimiento_interno', $matcheo->id_movimiento_interno)
                    ->where('id_extracto_bancario', '!=', $idExtracto)
                    ->get();
                foreach ($otras as $otro) {
                    $otro->estado = 0;
                    $otro->id_usuario_aprobador = $this->user?->cod_usuario;
                    $otro->fecha_matching = $this->fechaActual;
                    $otro->save();
                    TesExtractosBancariosEntity::where('id_extracto', $otro->id_extracto_bancario)->update([
                        'estado_conciliacion' => 'PENDIENTE',
                        'id_movimiento_match' => null,
                        'id_usuario_confirma' => $this->user?->cod_usuario,
                        'fecha_confirma' => $this->fechaActual,
                    ]);
                }
            }

            $matcheo->estado = $aprobar ? 1 : 0;
            $matcheo->id_usuario_aprobador = $this->user?->cod_usuario;
            $matcheo->fecha_matching = $this->fechaActual;
            if ($observaciones) {
                $matcheo->observaciones = $observaciones;
            }
            $matcheo->save();

            $extracto->estado_conciliacion = $aprobar ? 'CONCILIADO_MANUAL' : 'PENDIENTE';
            $extracto->id_movimiento_match = $aprobar ? $matcheo->id_movimiento_interno : null;
            $extracto->id_usuario_confirma = $this->user?->cod_usuario;
            $extracto->fecha_confirma = $this->fechaActual;
            $extracto->save();

            return $extracto;
        });
    }

    /**
     * Concilia varias líneas del extracto contra UN movimiento de Tesorería (R-00000722 p.12): p. ej.
     * el banco informa 3 transferencias de $50.000 y en el sistema hay un pago de $150.000.
     * Todo o nada, en una transacción. Corta si cualquier línea no cumple — ver CLAUDE.md, "una
     * guarda que protege plata nunca se apaga sola".
     */
    public function conciliarAgrupado(array $idsExtracto, $idMovimiento, $observaciones = null)
    {
        $idsExtracto = array_values(array_unique(array_map('intval', array_filter($idsExtracto))));
        if (count($idsExtracto) < 2) {
            throw new \Exception('Para conciliar agrupado elegí al menos dos líneas del extracto.');
        }
        if (!$idMovimiento) {
            throw new \Exception('Elegí el movimiento de Tesorería contra el que se concilian las líneas.');
        }

        return DB::transaction(function () use ($idsExtracto, $idMovimiento, $observaciones) {
            $lineas = TesExtractosBancariosEntity::lockForUpdate()->whereIn('id_extracto', $idsExtracto)->get();
            if ($lineas->count() !== count($idsExtracto)) {
                throw new \Exception('Alguna de las líneas elegidas no existe.');
            }
            $mov = \App\Models\Tesoreria\TesMovientosCuentaBancariaEntity::lockForUpdate()->find($idMovimiento);
            if (!$mov) {
                throw new \Exception("No existe el movimiento {$idMovimiento}.");
            }
            // Un movimiento anulado (o el propio movimiento de ANULACION) no respalda plata del banco.
            if (!TesRegistroExtractoRepository::movimientosVigentes()->where('id_movimiento', $idMovimiento)->exists()) {
                throw new \Exception("El movimiento {$idMovimiento} está anulado: no se puede conciliar.");
            }

            $tipoMov = $mov->tipo_movimiento;
            $suma = 0.0;
            foreach ($lineas as $l) {
                $ref = "La línea del {$l->fecha} por $" . number_format(abs((float) $l->importe), 2, ',', '.');
                if (str_starts_with((string) $l->estado_conciliacion, 'CONCILIADO')) {
                    throw new \Exception("{$ref} ya está conciliada. Deshacela antes de agruparla.");
                }
                if (empty($l->id_cuenta_bancaria)) {
                    throw new \Exception("{$ref} no tiene cuenta bancaria propia asignada: no se puede conciliar.");
                }
                // Misma cuenta ⇒ misma razón social (una cuenta pertenece a una sola razón).
                if ((int) $l->id_cuenta_bancaria !== (int) $mov->id_cuenta_bancaria) {
                    throw new \Exception("{$ref} es de otra cuenta bancaria que el movimiento.");
                }
                $tipo = TesConciliacionMatchingRepository::tipoMovimientoDeImporte($l->importe);
                if (!$tipo || $tipo !== $tipoMov) {
                    throw new \Exception("{$ref} no tiene el mismo sentido (débito/crédito) que el movimiento.");
                }
                $suma += abs((float) $l->importe);
            }

            if (abs($suma - abs((float) $mov->monto)) >= 0.01) {
                throw new \Exception('La suma de las líneas ($' . number_format($suma, 2, ',', '.')
                    . ') no coincide con el importe del movimiento ($' . number_format(abs((float) $mov->monto), 2, ',', '.') . ').');
            }

            if ($mov->conciliado_sin_extracto
                || TesConciliacionMatcheoEntity::where('estado', 1)->where('id_movimiento_interno', $idMovimiento)->exists()) {
                throw new \Exception("El movimiento {$idMovimiento} ya está conciliado contra otra línea del extracto.");
            }

            $tipoOrigen = $mov->id_pago
                ? ($mov->pago && $mov->pago->opa ? 'ORDEN_PAGO' : 'PAGO')
                : ($mov->id_orden_medio ? 'COBRANZA' : 'OPERACION_MANUAL');
            $obs = trim('Agrupada (' . count($idsExtracto) . ' líneas). ' . ($observaciones ?? ''));

            foreach ($lineas as $l) {
                TesConciliacionMatcheoEntity::create([
                    'id_extracto_bancario' => $l->id_extracto,
                    'id_movimiento_interno' => $mov->id_movimiento,
                    'tipo_origen_interno' => $tipoOrigen,
                    'score_obtenido' => 0,
                    'reglas_cumplidas' => ['Conciliación agrupada: suma = importe'],
                    'estado' => 1,
                    'id_usuario_aprobador' => $this->user?->cod_usuario,
                    'fecha_matching' => $this->fechaActual,
                    'observaciones' => mb_substr($obs, 0, 255),
                ]);
                $l->estado_conciliacion = 'CONCILIADO_MANUAL';
                $l->id_movimiento_match = $mov->id_movimiento;
                $l->id_usuario_confirma = $this->user?->cod_usuario;
                $l->fecha_confirma = $this->fechaActual;
                $l->save();
            }

            return $lineas;
        });
    }

    /**
     * Asientos que respaldan una línea conciliada, con sus cuentas (R-00000722 p.4): el visor los
     * muestra debajo de la línea. Según qué se concilió:
     *  - registro con asiento: REGISTRO_BANCARIO con numero_referencia = id_extracto;
     *  - pago: los de tb_cont_asientos_pago_historial del pago (PAGO / DEBITO_INSTRUMENTO);
     *  - cobranza: COBRANZA de la orden o DEPOSITO_VALORES del medio.
     * Sólo asientos vigentes de la razón de la línea. Lo que no se encuentra queda vacío y el visor
     * lo dice ("sin asiento vinculado"): es informativo, no valida nada.
     */
    private function adjuntarAsientos(TesExtractosBancariosEntity $extracto): void
    {
        $ids = collect();

        if (str_starts_with((string) $extracto->estado_conciliacion, 'CONCILIADO')) {
            $matcheo = $extracto->matcheos->first();
            $mov = $matcheo?->movimiento;

            if ($matcheo?->tipo_origen_interno === TesRegistroExtractoRepository::ORIGEN) {
                $ids = DB::table('tb_cont_asientos_contables')
                    ->where('asiento_modelo', TesRegistroExtractoRepository::MODELO_ASIENTO)
                    ->where('numero_referencia', $extracto->id_extracto)
                    ->pluck('id_asiento_contable');
            } elseif ($mov?->id_pago) {
                $ids = DB::table('tb_cont_asientos_pago_historial')
                    ->where('id_pago', $mov->id_pago)
                    ->where('es_contraasiento', 0)
                    ->pluck('id_asiento_contable');
            } elseif ($mov?->id_orden_medio) {
                $ids = DB::table('tb_cont_asientos_contables')
                    ->where(fn ($q) => $q
                        ->where(fn ($q) => $q->where('asiento_modelo', 'DEPOSITO_VALORES')->where('numero_referencia', $mov->id_orden_medio))
                        ->orWhere(fn ($q) => $q->where('asiento_modelo', 'COBRANZA')->where('numero_referencia', $mov->medio?->id_orden_cobranza)))
                    ->pluck('id_asiento_contable');
            }
        }

        $asientos = $ids->isEmpty() ? collect() : DB::table('tb_cont_asientos_contables')
            ->whereIn('id_asiento_contable', $ids->unique())
            ->where('vigente', 'ACTIVO')
            ->where('id_razon', $extracto->id_razon)
            ->orderBy('numero')
            ->get(['id_asiento_contable', 'numero', 'fecha_asiento', 'asiento_modelo', 'asiento_leyenda']);

        $lineas = $asientos->isEmpty() ? collect() : DB::table('tb_cont_asientos_contables_detalle as d')
            ->join('tb_cont_planes_cuentas_detalle as pc', 'pc.id_detalle_plan', '=', 'd.id_detalle_plan')
            ->whereIn('d.id_asiento_contable', $asientos->pluck('id_asiento_contable'))
            ->orderByDesc('d.monto_debe')
            ->get(['d.id_asiento_contable', 'pc.codigo_cuenta', 'pc.cuenta', 'd.monto_debe', 'd.monto_haber'])
            ->groupBy('id_asiento_contable');

        $extracto->setAttribute('asientos', $asientos->map(function ($a) use ($lineas) {
            $a->lineas = ($lineas[$a->id_asiento_contable] ?? collect())->values();
            return $a;
        })->values());
    }
}
