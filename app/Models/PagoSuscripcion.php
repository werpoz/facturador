<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PagoSuscripcion extends Model
{
    protected $table = 'pagos_suscripcion';

    protected $fillable = ['suscripcion_id', 'fecha', 'monto', 'meses', 'nota', 'user_id', 'vence_anterior', 'anulado_at', 'anulado_motivo'];

    protected function casts(): array
    {
        return ['fecha' => 'date', 'monto' => 'decimal:2', 'vence_anterior' => 'date', 'anulado_at' => 'datetime'];
    }
}
