<?php

namespace App\Http\Controllers\CostosPrestacionales\Repository;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Consumo prestacional por afiliado de Costos prestacionales (R-00000755). Viene del consumo
 * del Superdashboard de OSPF, adaptado a cómo se cargan los datos en Alba y OSV:
 *
 * - Liquidado: el importe aprobado de cada práctica de la liquidación (tb_liquidaciones_detalle),
 *   que ya descuenta los débitos y suma lo mismo que el total aprobado de la factura. Si la
 *   liquidación no tiene prácticas cargadas, se toma su total aprobado.
 * - Autorizado: monto_pagar de las autorizaciones vigentes. Va aparte y no suma al costo, porque
 *   la liquidación no guarda el número de la autorización y no se puede saber cuáles ya se
 *   facturaron (decisión del cliente, 22/12/2026).
 * - También suman discapacidad, reintegros reconocidos, prótesis y medicación de alto costo.
 *   Quedan afuera las recetas de farmacia: se liquidan aparte, sin afiliado.
 */
class ConsumoRepository
{
    private const FACTURA_ANULADA = 4;
    /** AUTORIZADA y PARCIALMENTE AUTORIZADA (tb_tipo_estado_prestacion). */
    public const AUTORIZACION_VIGENTE = [1, 6];
    /** Autorizado y Entregado (tb_protesis_estado_solicitud). */
    private const PROTESIS_VIGENTE = [2, 3];
    /** Hay comprobantes de discapacidad con un CUIT cargado como importe. */
    private const TOPE_COMPROBANTE = 100000000;
    private const LOTE = 5000;

    /** De dónde sale cada consumo. */
    public const LIQUIDADO = 'liquidado';
    public const AUTORIZADO = 'autorizado';
    public const DISCAPACIDAD = 'discapacidad';
    public const REINTEGROS = 'reintegros';
    public const PROTESIS = 'protesis';
    public const ALTO_COSTO = 'alto_costo';

    /**
     * Recorre el consumo del período línea por línea. Por cada una llama a
     * $linea($dni, $fecha, $monto, $origen, $fechaPeriodo, $idFactura):
     * - $fecha es la de la atención, que puede ser anterior al período.
     * - $fechaPeriodo es la que la hizo entrar en el período (en lo liquidado, la de liquidación).
     * - $idFactura viene solo en lo liquidado.
     */
    public function recorrerConsumo(string $desde, string $hasta, callable $linea): void
    {
        // Fuera los DNI que no son un afiliado con nombre en el padrón: hay DNI genéricos
        // (dígitos repetidos) que juntan liquidaciones de muchas personas.
        $conNombre = DB::table('tb_padron')
            ->whereRaw("TRIM(IFNULL(apellidos, '')) <> ''")
            ->pluck('dni')
            ->mapWithKeys(fn ($dni) => [self::dni($dni) => true])
            ->all();

        // Lo liquidado puede ser negativo: hay prácticas cargadas en negativo para corregir la
        // factura, y sin ellas no cierra con su total aprobado.
        $sumar = function ($dni, $fecha, $monto, string $origen, $fechaPeriodo = null, $idFactura = null) use ($conNombre, $linea) {
            $dni = self::dni($dni);
            $sinMonto = $origen === self::LIQUIDADO ? $monto == 0 : $monto <= 0;
            if ($dni === '' || $sinMonto || !$fecha || !isset($conNombre[$dni])) {
                return;
            }
            $linea($dni, (string) $fecha, (float) $monto, $origen, (string) ($fechaPeriodo ?? $fecha), $idFactura);
        };

        $this->sumarLiquidado($desde, $hasta, $sumar);
        $this->sumarAutorizado($desde, $hasta, $sumar);
        $this->sumarOtrasFuentes($desde, $hasta, $sumar);
    }

    /** Importe aprobado de cada liquidación de facturas no anuladas, mes a mes para no tener todo el período en memoria. */
    private function sumarLiquidado(string $desde, string $hasta, callable $sumar): void
    {
        for ($mes = Carbon::parse($desde)->startOfMonth(); $mes->lte(Carbon::parse($hasta)); $mes->addMonth()) {
            $inicio = max($desde, $mes->format('Y-m-d'));
            $fin = min($hasta, $mes->copy()->endOfMonth()->format('Y-m-d'));

            $liquidaciones = DB::table('tb_liquidaciones as l')
                ->join('tb_facturacion_datos as f', 'f.id_factura', '=', 'l.id_factura')
                ->where('f.estado', '<>', self::FACTURA_ANULADA)
                ->whereBetween('l.fecha_registra', [$inicio . ' 00:00:00', $fin . ' 23:59:59'])
                ->get(['l.id_liquidacion', 'l.id_factura', 'l.dni_afiliado', 'l.fecha_registra', 'l.total_aprobado']);

            foreach ($liquidaciones->chunk(self::LOTE) as $lote) {
                $practicas = DB::table('tb_liquidaciones_detalle')
                    ->whereIn('id_liquidacion', $lote->pluck('id_liquidacion')->all())
                    ->groupBy('id_liquidacion')
                    ->get(['id_liquidacion', DB::raw('SUM(IFNULL(monto_aprobado, 0)) as aprobado'), DB::raw('MIN(fecha_prestacion) as fecha')])
                    ->keyBy('id_liquidacion');

                foreach ($lote as $l) {
                    $p = $practicas[$l->id_liquidacion] ?? null;
                    $monto = $p !== null ? (float) $p->aprobado : (float) $l->total_aprobado;
                    $fechaLiquidacion = substr((string) $l->fecha_registra, 0, 10);
                    $sumar($l->dni_afiliado, $p->fecha ?? $fechaLiquidacion, $monto, self::LIQUIDADO, $fechaLiquidacion, $l->id_factura);
                }
            }
            unset($liquidaciones);
        }
    }

    /** Autorizaciones vigentes del período, por la fecha de autorización. */
    private function sumarAutorizado(string $desde, string $hasta, callable $sumar): void
    {
        $fecha = 'DATE(IFNULL(fecha_autorizacion, fecha_registra))';

        DB::table('tb_prestaciones_medicas')
            ->whereNull('deleted_at')
            ->whereIn('cod_tipo_estado', self::AUTORIZACION_VIGENTE)
            ->where('monto_pagar', '>', 0)
            ->whereBetween(DB::raw($fecha), [$desde, $hasta])
            ->get(['dni_afiliado', DB::raw("$fecha as fecha"), 'monto_pagar'])
            ->each(fn ($a) => $sumar($a->dni_afiliado, $a->fecha, (float) $a->monto_pagar, self::AUTORIZADO));
    }

    /** Discapacidad, reintegros reconocidos, prótesis y medicación de alto costo. */
    private function sumarOtrasFuentes(string $desde, string $hasta, callable $sumar): void
    {
        DB::table('tb_discapacidad')
            ->whereBetween('fecha_registra', [$desde, $hasta])
            ->where('monto_comprobante', '<', self::TOPE_COMPROBANTE)
            ->get(['cuil_beneficiario', 'fecha_registra', 'monto_comprobante'])
            ->each(fn ($d) => $sumar(substr((string) $d->cuil_beneficiario, 2, 8), $d->fecha_registra, (float) $d->monto_comprobante, self::DISCAPACIDAD));

        DB::table('tb_reintegros as r')
            ->join('tb_padron as p', 'p.id', '=', 'r.id_afiliados')
            ->where('r.importe_reconocido', '>', 0)
            ->whereBetween(DB::raw('IFNULL(r.fecha_transferencia, r.fecha_carga)'), [$desde, $hasta])
            ->get(['p.dni', DB::raw('IFNULL(r.fecha_transferencia, r.fecha_carga) as fecha'), 'r.importe_reconocido'])
            ->each(fn ($r) => $sumar($r->dni, $r->fecha, (float) $r->importe_reconocido, self::REINTEGROS));

        DB::table('tb_protesis')
            ->whereIn('id_estado', self::PROTESIS_VIGENTE)
            ->whereBetween('fecha_emision', [$desde, $hasta])
            ->get(['dni_afiliado', 'fecha_emision', 'importe_autorizado'])
            ->each(fn ($p) => $sumar($p->dni_afiliado, $p->fecha_emision, (float) $p->importe_autorizado, self::PROTESIS));

        DB::table('tb_medicacion_alto_costo')
            ->where(fn ($q) => $q->whereNull('estado_registro')->orWhere('estado_registro', '<>', 'ELIMINADO'))
            ->whereBetween('fecha_autorizacion', [$desde, $hasta])
            ->get(['dni_afiliado', 'fecha_autorizacion', 'importe_cubierto'])
            ->each(fn ($m) => $sumar($m->dni_afiliado, $m->fecha_autorizacion, (float) $m->importe_cubierto, self::ALTO_COSTO));
    }

    /** DNI normalizado: solo dígitos y sin ceros a la izquierda. */
    public static function dni($valor): string
    {
        return ltrim(preg_replace('/\D/', '', (string) $valor), '0');
    }
}
