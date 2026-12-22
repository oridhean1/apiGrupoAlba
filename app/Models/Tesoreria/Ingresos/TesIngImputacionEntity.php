<?php

namespace App\Models\Tesoreria\Ingresos;

use Illuminate\Database\Eloquent\Model;

class TesIngImputacionEntity extends Model
{
    protected $table = 'tb_tes_ing_imputacion';
    protected $primaryKey = 'id_imputacion';
    public $timestamps = false;

    protected $fillable = [
        'id_comprobante',
        'id_orden_cobranza',
        'id_comprobante_nc',
        'importe',
        'anulado',
        'cod_usuario',
        'fecha_registra',
        // R-00000737: quién y cuándo anuló la imputación (al quitar o reasignar una NC)
        'cod_usuario_anula',
        'fecha_anula',
    ];
}
