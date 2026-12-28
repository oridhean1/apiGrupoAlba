<?php

namespace App\Models\Tesoreria\Ingresos;

use Illuminate\Database\Eloquent\Model;

/** Factura a la que corresponde una ND y el monto asignado (R-00000762). Informativo: no mueve saldos. */
class TesIngNotaDebitoFacturaEntity extends Model
{
    protected $table = 'tb_tes_ing_nd_factura';
    protected $primaryKey = 'id_nd_factura';
    public $timestamps = false;

    protected $fillable = [
        'id_comprobante_nd',
        'id_comprobante',
        'importe',
    ];
}
