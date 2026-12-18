<?php

namespace App\Http\Controllers\Tesoreria\Repository;

use App\Models\Tesoreria\TesMovientosCuentaBancariaEntity;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Histórico de movimientos de las cuentas bancarias de una razón social, con su estado de
 * conciliación (R-00000722 p.9). Los movimientos nacen de órdenes de pago, órdenes de cobranza,
 * operaciones manuales y registros desde el extracto; esta pantalla los muestra todos, estén o no
 * en un extracto importado.
 *
 * Cada fila es lo que informa el banco: una transferencia, un eCheq acreditado, un medio de cobro
 * (retesteo 16/12). Las ANULACIONES de cobranza no se listan: son la reversión interna de una orden
 * de cobranza, no un movimiento del banco (el cobro original sí aparece, como ANULADO).
 *
 * Estado de cada movimiento:
 *  - ANULADO: el propio movimiento de ANULACION o uno que tiene su ANULACION posterior;
 *  - CONCILIADO: tiene al menos un matcheo aprobado (una o varias líneas del extracto) o se
 *    concilió a mano sin extracto (p.8, conciliado_sin_extracto = 1);
 *  - PENDIENTE: el resto.
 */
class TesConciliacionMovimientosRepository
{
    public const ESTADOS = ['PENDIENTE', 'CONCILIADO', 'ANULADO'];

    public function listar(array $f): array
    {
        // Una razón social ve sólo sus cuentas: sin razón no se lista nada (no hay "Todas").
        if (empty($f['id_razon'])) {
            throw new \Exception('Elegí la razón social.');
        }
        if (empty($f['desde']) || empty($f['hasta'])) {
            throw new \Exception('Indicá el período (desde y hasta).');
        }
        $estado = strtoupper((string) ($f['estado'] ?? ''));
        if ($estado !== '' && !in_array($estado, self::ESTADOS, true)) {
            throw new \Exception("Estado desconocido: {$estado}.");
        }

        $t = 'tb_tes_movimiento_cuenta_bancaria';
        $anulado = "({$t}.descripcion LIKE 'ANULACION %' OR EXISTS (SELECT 1 FROM {$t} an"
            . " WHERE an.id_cuenta_bancaria = {$t}.id_cuenta_bancaria AND an.id_movimiento > {$t}.id_movimiento"
            . " AND (an.descripcion = CONCAT('ANULACION ', {$t}.descripcion)"
            . " OR (an.id_orden_medio = {$t}.id_orden_medio AND an.descripcion LIKE 'ANULACION %'))))";
        $conciliado = "({$t}.conciliado_sin_extracto = 1 OR EXISTS (SELECT 1 FROM tb_tes_conciliacion_matcheo cm"
            . " WHERE cm.id_movimiento_interno = {$t}.id_movimiento AND cm.estado = 1))";

        $movs = TesMovientosCuentaBancariaEntity::query()
            ->select("{$t}.*")
            ->selectRaw("CASE WHEN {$anulado} THEN 'ANULADO' WHEN {$conciliado} THEN 'CONCILIADO' ELSE 'PENDIENTE' END AS estado_conciliacion")
            ->join('tb_tes_cuentas_bancarias as cb', 'cb.id_cuenta_bancaria', '=', "{$t}.id_cuenta_bancaria")
            ->where('cb.id_razon', $f['id_razon'])
            ->whereRaw("NOT ({$t}.id_orden_medio IS NOT NULL AND COALESCE({$t}.descripcion, '') LIKE 'ANULACION %')")
            ->when(!empty($f['id_cuenta_bancaria']), fn($q) => $q->where("{$t}.id_cuenta_bancaria", $f['id_cuenta_bancaria']))
            ->where(DB::raw("DATE({$t}.fecha_movimiento)"), '>=', $f['desde'])
            ->where(DB::raw("DATE({$t}.fecha_movimiento)"), '<=', $f['hasta'])
            ->when($estado === 'ANULADO', fn($q) => $q->whereRaw($anulado))
            ->when($estado === 'CONCILIADO', fn($q) => $q->whereRaw("NOT {$anulado}")->whereRaw($conciliado))
            ->when($estado === 'PENDIENTE', fn($q) => $q->whereRaw("NOT {$anulado}")->whereRaw("NOT {$conciliado}"))
            ->with([
                'cuenta.entidadBancaria',
                'pago.opa.proveedor',
                'pago.opa.prestador',
                'abono.formaPago',
                'medio.orden.cliente',
                'medio.formaPago',
                'operacion',
                'usuarioConciliacion',
                'matcheos' => fn($q) => $q->where('estado', 1)->with(['extracto', 'usuarioAprobador']),
            ])
            ->orderByDesc("{$t}.fecha_movimiento")
            ->orderByDesc("{$t}.id_movimiento")
            ->get();

        $filas = $movs->map(fn($m) => $this->fila($m))->values();

        return [
            'movimientos' => $filas,
            'resumen' => [
                'total' => $filas->count(),
                'pendientes' => $filas->where('estado_conciliacion', 'PENDIENTE')->count(),
                'conciliados' => $filas->where('estado_conciliacion', 'CONCILIADO')->count(),
                'anulados' => $filas->where('estado_conciliacion', 'ANULADO')->count(),
                'ingresos' => round($filas->where('estado_conciliacion', '!=', 'ANULADO')->where('tipo_movimiento', 'INGRESO')->sum('monto'), 2),
                'egresos' => round($filas->where('estado_conciliacion', '!=', 'ANULADO')->where('tipo_movimiento', 'EGRESO')->sum('monto'), 2),
            ],
        ];
    }

    /**
     * Concilia a mano un movimiento interno que no tiene línea de extracto contra la cual
     * conciliarse (R-00000722 p.8), dejando quién, cuándo y por qué. Corta si falta el motivo, si el
     * movimiento es de otra razón social que la de la pantalla, si está anulado o ya conciliado.
     */
    public function conciliarSinExtracto($idMovimiento, $idRazon, $motivo): array
    {
        $motivo = trim((string) $motivo);
        if (mb_strlen($motivo) < 5) {
            throw new \Exception('Indicá el motivo de la conciliación sin extracto (es la única constancia que queda).');
        }

        return DB::transaction(function () use ($idMovimiento, $idRazon, $motivo) {
            $mov = $this->movimientoDeLaRazon($idMovimiento, $idRazon);
            if (!TesRegistroExtractoRepository::movimientosVigentes()->where('id_movimiento', $mov->id_movimiento)->exists()) {
                throw new \Exception('El movimiento está anulado: no se concilia.');
            }
            if (TesMovientosCuentaBancariaEntity::where('id_movimiento', $mov->id_movimiento)->conciliado()->exists()) {
                throw new \Exception('El movimiento ya está conciliado.');
            }
            $mov->conciliado_sin_extracto = 1;
            $mov->id_usuario_conciliacion = Auth::user()?->cod_usuario;
            $mov->fecha_conciliacion = now('America/Argentina/Buenos_Aires');
            $mov->obs_conciliacion = mb_substr($motivo, 0, 255);
            $mov->save();

            return $this->fila($this->recargar($mov->id_movimiento));
        });
    }

    /** Deshace una conciliación sin extracto: el movimiento vuelve a pendiente. */
    public function deshacerSinExtracto($idMovimiento, $idRazon): array
    {
        return DB::transaction(function () use ($idMovimiento, $idRazon) {
            $mov = $this->movimientoDeLaRazon($idMovimiento, $idRazon);
            if (!$mov->conciliado_sin_extracto) {
                throw new \Exception('El movimiento no está conciliado sin extracto. Si se concilió contra una línea, deshacelo desde el Visor.');
            }
            $mov->conciliado_sin_extracto = 0;
            $mov->id_usuario_conciliacion = null;
            $mov->fecha_conciliacion = null;
            $mov->obs_conciliacion = null;
            $mov->save();

            return $this->fila($this->recargar($mov->id_movimiento));
        });
    }

    /** El movimiento, bloqueado, sólo si su cuenta es de la razón de la pantalla. Sin razón corta. */
    private function movimientoDeLaRazon($idMovimiento, $idRazon): TesMovientosCuentaBancariaEntity
    {
        if (empty($idRazon)) {
            throw new \Exception('Elegí la razón social.');
        }
        $mov = TesMovientosCuentaBancariaEntity::lockForUpdate()->find($idMovimiento);
        if (!$mov) {
            throw new \Exception("No existe el movimiento {$idMovimiento}.");
        }
        $razonCuenta = DB::table('tb_tes_cuentas_bancarias')->where('id_cuenta_bancaria', $mov->id_cuenta_bancaria)->value('id_razon');
        if (empty($razonCuenta)) {
            throw new \Exception('La cuenta del movimiento no tiene razón social asignada: no se puede conciliar.');
        }
        if ((int) $razonCuenta !== (int) $idRazon) {
            throw new \Exception('El movimiento es de una cuenta de otra razón social.');
        }
        return $mov;
    }

    private function recargar($idMovimiento): TesMovientosCuentaBancariaEntity
    {
        $t = 'tb_tes_movimiento_cuenta_bancaria';
        return TesMovientosCuentaBancariaEntity::query()
            ->select("{$t}.*")
            ->selectRaw("CASE WHEN conciliado_sin_extracto = 1 OR EXISTS (SELECT 1 FROM tb_tes_conciliacion_matcheo cm WHERE cm.id_movimiento_interno = {$t}.id_movimiento AND cm.estado = 1) THEN 'CONCILIADO' ELSE 'PENDIENTE' END AS estado_conciliacion")
            ->with(['cuenta.entidadBancaria', 'pago.opa.proveedor', 'pago.opa.prestador', 'medio.orden.cliente', 'operacion', 'usuarioConciliacion',
                'matcheos' => fn($q) => $q->where('estado', 1)->with(['extracto', 'usuarioAprobador'])])
            ->findOrFail($idMovimiento);
    }

    private function fila(TesMovientosCuentaBancariaEntity $m): array
    {
        $opa = $m->pago?->opa;
        $orden = $m->medio?->orden;

        // Medio con el que lo informa el banco (transferencia, eCheq...). Los movimientos de pago
        // anteriores al 2026-12-18 no guardan el abono (podían sumar varias transferencias).
        $medio = $m->abono?->formaPago?->tipo_pago ?? $m->medio?->formaPago?->tipo_pago;
        $referenciaMedio = $m->abono?->numero_echeq ?: $m->medio?->referencia;

        if ($m->id_pago) {
            $origen = $opa ? 'ORDEN_PAGO' : 'PAGO';
            $numero = $opa?->num_orden_pago ?? $m->pago?->num_pago;
            $contraparte = $opa?->proveedor ?? $opa?->prestador;
        } elseif ($m->id_orden_medio) {
            $origen = 'COBRANZA';
            $numero = $orden?->numero ? 'OC-' . str_pad((string) $orden->numero, 6, '0', STR_PAD_LEFT) : null;
            $contraparte = $orden?->cliente;
        } elseif ($m->id_operacion) {
            $origen = 'OPERACION_MANUAL';
            $numero = 'Op. ' . $m->id_operacion;
            $contraparte = null;
        } else {
            // Registros desde el extracto (comisiones, impuestos, traspasos) y sus anulaciones.
            $origen = 'OTRO';
            $numero = null;
            $contraparte = null;
        }

        $primero = $m->matcheos->sortBy('fecha_matching')->first();
        $sinExtracto = (bool) $m->conciliado_sin_extracto;

        return [
            'id_movimiento' => $m->id_movimiento,
            'fecha_movimiento' => $m->fecha_movimiento,
            'tipo_movimiento' => $m->tipo_movimiento,
            'monto' => (float) $m->monto,
            'descripcion' => $m->descripcion,
            'observaciones' => $m->operacion?->observaciones,
            'id_cuenta_bancaria' => $m->id_cuenta_bancaria,
            'cuenta' => $m->cuenta?->nombre_cuenta,
            'banco' => $m->cuenta?->entidadBancaria?->descripcion_banco,
            'origen' => $origen,
            'medio' => $medio,
            'referencia_medio' => $referenciaMedio,
            'numero' => $numero,
            'contraparte' => $contraparte?->razon_social,
            'contraparte_cuit' => $contraparte?->cuit,
            'estado_conciliacion' => $m->estado_conciliacion,
            'conciliado_sin_extracto' => $sinExtracto,
            'obs_conciliacion' => $m->obs_conciliacion,
            'conciliado_por' => $sinExtracto ? $m->usuarioConciliacion?->nombre_apellidos : $primero?->usuarioAprobador?->nombre_apellidos,
            'fecha_conciliacion' => $sinExtracto ? $m->fecha_conciliacion : $primero?->fecha_matching,
            // Una o varias líneas (conciliación agrupada, p.12).
            'lineas_extracto' => $m->matcheos->map(fn($c) => [
                'id_extracto' => $c->id_extracto_bancario,
                'fecha' => $c->extracto?->fecha,
                'concepto' => $c->extracto?->concepto,
                'referencia' => $c->extracto?->referencia,
                'importe' => (float) $c->extracto?->importe,
            ])->values(),
        ];
    }
}
