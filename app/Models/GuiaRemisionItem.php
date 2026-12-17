<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GuiaRemisionItem extends Model
{
    protected $table = 'guia_remision_items';

    protected $fillable = ['guia_remision_id', 'producto_id', 'codigo', 'descripcion', 'unidad_medida', 'cantidad'];

    protected function casts(): array
    {
        return ['cantidad' => 'decimal:3'];
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(GuiaRemision::class, 'guia_remision_id');
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }
}
