<?php

namespace App\Models\Tesoreria;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TesMovientosCuentaBancariaEntity extends Model
{
    use HasFactory;

    protected $table = 'tb_tes_movimiento_cuenta_bancaria';
    protected $primaryKey = 'id_movimiento';
    public $timestamps = false;

    protected $fillable = [
        'id_cuenta_bancaria',
        'id_usuario',
        'fecha_movimiento',
        'monto',
        'tipo_movimiento',
        'id_pago',
        // Abono (transferencia / eCheq) que originó el movimiento: uno por cada uno (R-00000722 p.8)
        'id_pago_parcial',
        'descripcion',
        'id_operacion',
        'id_orden_medio',
        // Conciliado a mano sin línea de extracto (R-00000722 p.8)
        'conciliado_sin_extracto',
        'id_usuario_conciliacion',
        'fecha_conciliacion',
        'obs_conciliacion',
    ];

    /**
     * Conciliado = tiene una línea del extracto aprobada (matcheo estado 1) o se concilió a mano sin
     * extracto (p.8). TODO lo que pregunte "¿está conciliado?" usa estos scopes: si mira sólo los
     * matcheos, un movimiento conciliado sin extracto se cuela como candidato o se deja anular.
     */
    public function scopeConciliado($query)
    {
        return $query->where(fn($q) => $q
            ->where($this->getTable() . '.conciliado_sin_extracto', 1)
            ->orWhereHas('matcheos', fn($m) => $m->where('estado', 1)));
    }

    public function scopeSinConciliar($query)
    {
        return $query->where($this->getTable() . '.conciliado_sin_extracto', 0)
            ->whereDoesntHave('matcheos', fn($m) => $m->where('estado', 1));
    }

    public function abono()
    {
        return $this->belongsTo(TesPagosParciales::class, 'id_pago_parcial', 'id_pago_parcial');
    }

    public function usuarioConciliacion()
    {
        return $this->belongsTo(\App\Models\User::class, 'id_usuario_conciliacion', 'cod_usuario');
    }

    public function cuenta()
    {
        return $this->hasOne(TesCuentasBancariasEntity::class, 'id_cuenta_bancaria', 'id_cuenta_bancaria');
    }

    public function pago()
    {
        return $this->hasOne(TesPagoEntity::class, 'id_pago', 'id_pago');
    }

    public function operacion()
    {
        return $this->hasOne(TesOperacionesManualesEntity::class, 'id_operacion', 'id_operacion');
    }

    public function matcheos()
    {
        return $this->hasMany(TesConciliacionMatcheoEntity::class, 'id_movimiento_interno', 'id_movimiento');
    }

    /** Medio de cobro (circuito de ingresos) que originó el movimiento. R-00000689 E2. */
    public function medio()
    {
        return $this->hasOne(\App\Models\Tesoreria\Ingresos\TesIngOrdenMedioEntity::class, 'id_orden_medio', 'id_orden_medio');
    }
}
