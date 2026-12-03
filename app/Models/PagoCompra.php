<?php

namespace App\Models;

use App\Enums\MedioPago;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lo que se le pagó a un proveedor por una compra. Solo se anula junto con su compra. */
class PagoCompra extends Model
{
    protected $table = 'pagos_compra';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'medio' => MedioPago::class,
            'fecha' => 'date',
            'monto' => 'decimal:2',
            'anulado_at' => 'datetime',
        ];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function compra(): BelongsTo
    {
        return $this->belongsTo(Compra::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
