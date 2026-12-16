<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R-00000722 p.8: un movimiento interno de la cuenta se puede conciliar a mano, sin línea de
 * extracto, dejando quién, cuándo y por qué. Columnas en el propio movimiento: la tabla de matcheo
 * exige una línea de extracto. INT con signo como el resto de la tabla (tb_usuarios.cod_usuario).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('tb_tes_movimiento_cuenta_bancaria', 'conciliado_sin_extracto')) {
            DB::statement("ALTER TABLE tb_tes_movimiento_cuenta_bancaria
                ADD COLUMN conciliado_sin_extracto TINYINT(1) NOT NULL DEFAULT 0,
                ADD COLUMN id_usuario_conciliacion INT NULL DEFAULT NULL,
                ADD COLUMN fecha_conciliacion DATETIME NULL DEFAULT NULL,
                ADD COLUMN obs_conciliacion VARCHAR(255) NULL DEFAULT NULL,
                ADD INDEX idx_mov_conciliado_sin_extracto (conciliado_sin_extracto)");
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('tb_tes_movimiento_cuenta_bancaria', 'conciliado_sin_extracto')) {
            DB::statement('ALTER TABLE tb_tes_movimiento_cuenta_bancaria
                DROP INDEX idx_mov_conciliado_sin_extracto,
                DROP COLUMN conciliado_sin_extracto, DROP COLUMN id_usuario_conciliacion,
                DROP COLUMN fecha_conciliacion, DROP COLUMN obs_conciliacion');
        }
    }
};
