<?php

namespace App\Models;

use App\Enums\EstadoCompra;
use App\Enums\FormaPagoCompra;
use App\Enums\TipoDocumentoCompra;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Documento de un proveedor (factura, boleta…). Se registra completo de una vez y no se edita:
 * un error se corrige anulándola (CompraService::anular) y registrándola de nuevo.
 */
class Compra extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'tipo_documento' => TipoDocumentoCompra::class,
            'forma_pago' => FormaPagoCompra::class,
            'estado' => EstadoCompra::class,
            'fecha_emision' => 'date',
            'fecha_vencimiento' => 'date',
            'op_gravadas' => 'decimal:2',
            'op_exoneradas' => 'decimal:2',
            'op_inafectas' => 'decimal:2',
            'igv' => 'decimal:2',
            'total' => 'decimal:2',
            'pagado' => 'decimal:2',
            'saldo' => 'decimal:2',
            'vigente' => 'boolean',
            'anulada_at' => 'datetime',
        ];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(CompraItem::class);
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(PagoCompra::class);
    }

    public function movimientosStock(): HasMany
    {
        return $this->hasMany(MovimientoStock::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** "F001-123" */
    public function getDocumentoAttribute(): string
    {
        return "{$this->serie}-{$this->numero}";
    }

    public function estaVencida(): bool
    {
        return in_array($this->estado, EstadoCompra::conSaldo(), true)
            && $this->fecha_vencimiento?->lt(today());
    }

    public function etiquetaBitacora(): string
    {
        return "compra {$this->tipo_documento->getLabel()} {$this->documento} de {$this->proveedor?->razon_social}";
    }
}
