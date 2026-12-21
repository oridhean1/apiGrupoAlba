<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R-00000722 p.8 (retesteo 16/12): el movimiento de la cuenta tiene que ser lo que informa el
 * banco (cada transferencia, cada eCheq), no la orden. Se guarda el abono (pago parcial) que lo
 * originó. INT con signo como tb_tes_pago_parcial.id_pago_parcial. Sin FK: los movimientos viejos
 * no lo tienen y quedan en NULL.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('tb_tes_movimiento_cuenta_bancaria', 'id_pago_parcial')) {
            DB::statement("ALTER TABLE tb_tes_movimiento_cuenta_bancaria
                ADD COLUMN id_pago_parcial INT NULL DEFAULT NULL AFTER id_pago,
                ADD INDEX idx_mov_pago_parcial (id_pago_parcial)");
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('tb_tes_movimiento_cuenta_bancaria', 'id_pago_parcial')) {
            DB::statement('ALTER TABLE tb_tes_movimiento_cuenta_bancaria
                DROP INDEX idx_mov_pago_parcial, DROP COLUMN id_pago_parcial');
        }
    }
};
