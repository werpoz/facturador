<?php

namespace App\Models;

use App\Enums\TipoAfectacionIgv;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompraItem extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'tipo_afectacion_igv' => TipoAfectacionIgv::class,
            'cantidad' => 'decimal:4',
            'costo_unitario' => 'decimal:10',
            'valor_unitario' => 'decimal:10',
            'valor_compra' => 'decimal:2',
            'igv' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }

    public function compra(): BelongsTo
    {
        return $this->belongsTo(Compra::class);
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }
}
