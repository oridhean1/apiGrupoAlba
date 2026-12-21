<?php

namespace App\Http\Controllers\Utils;

use Illuminate\Support\Facades\DB;

/**
 * Oculta de los listados lo cargado con una razón social inactiva (config/razones.php).
 *
 * Solo se usa en listados, búsquedas, tableros y reportes. Lo que se busca por id (detalle de
 * OPA, historial de asientos, crons, controles de duplicados) NO debe filtrarse: si la factura
 * "desaparece" ahí, se rompe o deja pasar un duplicado.
 *
 * Con el flag apagado (OSV) o sin razones inactivas, todo devuelve una condición neutra.
 *
 * Dónde está la razón social:
 *  - tb_facturacion_datos.id_locatorio (en otras tablas id_locatorio es tb_locatorio: no usar).
 *  - id_razon en asientos, comprobantes de venta, órdenes de cobranza, importaciones,
 *    cuentas bancarias y extractos.
 *  - Las OPAs casi nunca tienen id_razon: se usa la de su factura (condicionOpa).
 *  - Pagos, movimientos y cheques: por su OPA o su cuenta bancaria.
 */
class RazonesInactivas
{
    /** @var int[]|null */
    private static $ids = null;

    public static function activo(): bool
    {
        return (bool) config('razones.ocultar_inactivas', false);
    }

    /**
     * Ids de las razones inactivas (se consultan una vez por request). Vacío si el flag está apagado.
     *
     * @return int[]
     */
    public static function ids(): array
    {
        if (!self::activo()) {
            return [];
        }
        if (self::$ids === null) {
            self::$ids = DB::table('tb_razones_sociales')
                ->where('activo', 0)
                ->pluck('id_razon')
                ->map(fn ($id) => (int) $id)
                ->all();
        }
        return self::$ids;
    }

    /** Solo para pruebas: fija los ids a ocultar (null vuelve a leerlos de la base). */
    public static function fijar(?array $ids): void
    {
        self::$ids = $ids === null ? null : array_map('intval', $ids);
    }

    private static function lista(): string
    {
        return implode(',', self::ids());
    }

    /**
     * Condición SQL (sin AND adelante) para una columna con la razón social.
     * Un NULL se deja ver: no sabemos de qué razón es.
     */
    public static function condicion(string $columna): string
    {
        if (!self::ids()) {
            return '1 = 1';
        }
        return "({$columna} IS NULL OR {$columna} NOT IN (" . self::lista() . '))';
    }

    /**
     * Condición SQL para una orden de pago, dado el alias (o nombre) de tb_tes_orden_pago.
     * Mismo criterio que el filtro por razón social de la búsqueda de OPAs: la razón de las
     * facturas de su detalle (se oculta solo si TODAS son de razones inactivas); sin detalle
     * (anticipos), la propia id_razon o la de su id_factura.
     */
    public static function condicionOpa(string $opa): string
    {
        if (!self::ids()) {
            return '1 = 1';
        }
        $l = self::lista();
        // Ojo con los NULL: un "NULL IN (...)" vuelve NULL toda la condición y la fila se oculta.
        // Por eso COALESCE en id_razon; en los EXISTS no hace falta (un NULL ahí simplemente no matchea).
        return "NOT (
            (EXISTS (SELECT 1 FROM tb_tes_orden_pago_detalle rzd
                     JOIN tb_facturacion_datos rzf ON rzf.id_factura = rzd.id_factura
                     WHERE rzd.id_orden_pago = {$opa}.id_orden_pago AND rzf.id_locatorio IN ({$l}))
             AND NOT EXISTS (SELECT 1 FROM tb_tes_orden_pago_detalle rzd
                     LEFT JOIN tb_facturacion_datos rzf ON rzf.id_factura = rzd.id_factura
                     WHERE rzd.id_orden_pago = {$opa}.id_orden_pago
                       AND (rzf.id_locatorio IS NULL OR rzf.id_locatorio NOT IN ({$l}))))
            OR (NOT EXISTS (SELECT 1 FROM tb_tes_orden_pago_detalle rzd WHERE rzd.id_orden_pago = {$opa}.id_orden_pago)
                AND (COALESCE({$opa}.id_razon, 0) IN ({$l})
                     OR EXISTS (SELECT 1 FROM tb_facturacion_datos rzf
                                WHERE rzf.id_factura = {$opa}.id_factura AND rzf.id_locatorio IN ({$l}))))
        )";
    }

    /** Condición SQL para algo que cuelga de una OPA, dada la columna con el id de la orden. */
    public static function condicionPorOpa(string $columnaIdOpa): string
    {
        if (!self::ids()) {
            return '1 = 1';
        }
        return "({$columnaIdOpa} IS NULL OR EXISTS (SELECT 1 FROM tb_tes_orden_pago rzo
                 WHERE rzo.id_orden_pago = {$columnaIdOpa} AND " . self::condicionOpa('rzo') . '))';
    }

    /** Condición SQL para algo que cuelga de una cuenta bancaria, dada la columna con su id. */
    public static function condicionPorCuenta(string $columnaIdCuenta): string
    {
        if (!self::ids()) {
            return '1 = 1';
        }
        return "({$columnaIdCuenta} IS NULL OR {$columnaIdCuenta} NOT IN (
                 SELECT rzc.id_cuenta_bancaria FROM tb_tes_cuentas_bancarias rzc
                 WHERE rzc.id_razon IN (" . self::lista() . ')))';
    }

    /** Condición SQL para algo que cuelga de una factura, dada la columna con su id. */
    public static function condicionPorFactura(string $columnaIdFactura): string
    {
        if (!self::ids()) {
            return '1 = 1';
        }
        return "({$columnaIdFactura} IS NULL OR {$columnaIdFactura} NOT IN (
                 SELECT rzf.id_factura FROM tb_facturacion_datos rzf
                 WHERE rzf.id_locatorio IN (" . self::lista() . ')))';
    }

    // Atajos para query builder / Eloquent. Devuelven el mismo $query.

    public static function filtrar($query, string $columna)
    {
        return self::ids() ? $query->whereRaw(self::condicion($columna)) : $query;
    }

    public static function filtrarOpa($query, string $opa)
    {
        return self::ids() ? $query->whereRaw(self::condicionOpa($opa)) : $query;
    }

    public static function filtrarPorOpa($query, string $columnaIdOpa)
    {
        return self::ids() ? $query->whereRaw(self::condicionPorOpa($columnaIdOpa)) : $query;
    }

    public static function filtrarPorCuenta($query, string $columnaIdCuenta)
    {
        return self::ids() ? $query->whereRaw(self::condicionPorCuenta($columnaIdCuenta)) : $query;
    }

    public static function filtrarPorFactura($query, string $columnaIdFactura)
    {
        return self::ids() ? $query->whereRaw(self::condicionPorFactura($columnaIdFactura)) : $query;
    }
}
