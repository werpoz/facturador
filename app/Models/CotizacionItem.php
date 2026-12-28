<?php

namespace App\Models;

use App\Enums\TipoAfectacionIgv;
use App\Enums\UnidadMedida;
use App\Exceptions\CotizacionInmutable;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;

class CotizacionItem extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'cotizacion_id', 'producto_id', 'codigo', 'descripcion', 'unidad_medida',
        'cantidad', 'precio_unitario', 'valor_unitario', 'valor_referencial', 'tipo_afectacion_igv',
        'valor_venta', 'igv', 'total', 'orden',
    ];

    protected function casts(): array
    {
        return [
            'unidad_medida' => UnidadMedida::class,
            'tipo_afectacion_igv' => TipoAfectacionIgv::class,
            'cantidad' => 'decimal:4',
            'precio_unitario' => 'decimal:4',
            'valor_unitario' => 'decimal:10',
            'valor_referencial' => 'decimal:10',
            'valor_venta' => 'decimal:2',
            'igv' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        $impedir = fn () => throw new CotizacionInmutable('Los ítems de una cotización no se pueden modificar.');
        static::updating($impedir);
        static::deleting($impedir);
    }

    /** Same line as far as price is concerned: product, description, unit, tax type and unit price. */
    public function mismoPrecio(?int $productoId, string $descripcion, UnidadMedida $unidad, string|float $precio, TipoAfectacionIgv $afectacion): bool
    {
        return (int) $this->producto_id === (int) $productoId
            && ($productoId || $this->descripcion === $descripcion)
            && $this->unidad_medida === $unidad
            && $this->tipo_afectacion_igv === $afectacion
            && BigDecimal::of($this->precio_unitario)->isEqualTo((string) $precio);
    }
}
