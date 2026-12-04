<?php

namespace App\Models\liquidaciones;

use Illuminate\Database\Eloquent\Model;

/**
 * Prestación de una Liquidación Hospitalaria, importada desde el Excel "Débitos Modelo Exportación" (R-00000368).
 */
class LiqHospitalariaEntity extends Model
{
    protected $table = 'tb_liq_hospitalarias';
    protected $primaryKey = 'id_liq_hospitalaria';
    public $timestamps = false;

    protected $fillable = [
        'nro_pedido',
        'hoja',
        'comp_gasto',
        'pres_gasto',
        'afil_gasto',
        'nro_cuil',
        'tipodoc',
        'nrodoc',
        'imp_gasto',
        'practica',
        'cantidad',
        'mes_presta',
        'periodo_prestacion',
        'cmp_osmita',
        'cmp_fecha',
        'periodo_liquidacion',
        'fechiniapo',
        'origen',
        'tipo_regimen',
        'cod_usuario',
        'fecha_importacion',
    ];
}
