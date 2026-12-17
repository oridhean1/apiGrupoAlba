<?php

namespace App\Models\Tesoreria\Ingresos;

use App\Models\Contabilidad\RazonCuentaContableEntity;
use Illuminate\Database\Eloquent\Model;

class TesIngRetencionEntity extends Model
{
    protected $table = 'tb_tes_ing_retencion';
    protected $primaryKey = 'id_retencion';
    public $timestamps = false;

    protected $fillable = [
        'id_orden_cobranza',
        'tipo_retencion',
        'numero_certificado',
        'fecha_retencion',
        'importe',
    ];

    public const GANANCIAS = 'GANANCIAS';
    public const IIBB_BA = 'IIBB_BA';
    public const IIBB_CABA = 'IIBB_CABA';

    /**
     * Retenciones sufridas que se cargan en la orden de cobranza (`tipo_retencion`, varchar 20) con
     * la cuenta contable de cada una. Las de IIBB sólo con config('tesoreria.retencion_iibb_jurisdiccion')
     * (R-00000728, sólo Alba): sin el flag, Ganancias es la única, como antes.
     */
    public static function tipos(): array
    {
        $tipos = [
            self::GANANCIAS => ['descripcion' => 'Ganancias', 'cuenta' => RazonCuentaContableEntity::TIPO_VENTA_RET_GANANCIAS],
        ];
        if (config('tesoreria.retencion_iibb_jurisdiccion')) {
            $tipos[self::IIBB_BA] = ['descripcion' => 'IIBB Buenos Aires', 'cuenta' => RazonCuentaContableEntity::TIPO_VENTA_RET_IIBB_BA];
            $tipos[self::IIBB_CABA] = ['descripcion' => 'IIBB CABA', 'cuenta' => RazonCuentaContableEntity::TIPO_VENTA_RET_IIBB_CABA];
        }
        return $tipos;
    }

    /** Texto para recibo y asiento. Conoce todos los tipos, con o sin flag: lo ya guardado se muestra igual. */
    public static function descripcion(?string $tipo): string
    {
        return [
            self::GANANCIAS => 'Ganancias',
            self::IIBB_BA => 'IIBB Buenos Aires',
            self::IIBB_CABA => 'IIBB CABA',
        ][$tipo ?: self::GANANCIAS] ?? (string) $tipo;
    }
}
