<?php

namespace App\Models;

use App\Enums\EstadoComprobante;
use App\Enums\EstadoPedido;
use App\Enums\Moneda;
use App\Exceptions\PedidoInmutable;
use App\Models\Concerns\RegistraBitacora;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A taken order never changes: it is voided and a new one is made. */
class Pedido extends Model
{
    use RegistraBitacora;

    private const MUTABLE = ['estado', 'comprobante_id', 'updated_at'];

    protected $fillable = [
        'empresa_id', 'sucursal_id', 'cliente_id', 'numero', 'fecha', 'moneda',
        'op_gravadas', 'op_exoneradas', 'op_inafectas', 'op_gratuitas', 'igv_gratuitas', 'igv', 'total',
        'estado', 'reserva_stock', 'cotizacion_id', 'comprobante_id', 'observaciones', 'user_id',
    ];

    protected function casts(): array
    {
        return [
            'estado' => EstadoPedido::class,
            'moneda' => Moneda::class,
            'fecha' => 'date',
            'reserva_stock' => 'boolean',
            'op_gravadas' => 'decimal:2',
            'op_exoneradas' => 'decimal:2',
            'op_inafectas' => 'decimal:2',
            'op_gratuitas' => 'decimal:2',
            'igv_gratuitas' => 'decimal:2',
            'igv' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Pedido $p) {
            if (array_diff(array_keys($p->getDirty()), self::MUTABLE) !== []) {
                throw new PedidoInmutable("El pedido {$p->codigo} no se puede modificar: anúlalo y registra uno nuevo.");
            }
        });
        static::deleting(fn (Pedido $p) => throw new PedidoInmutable("El pedido {$p->codigo} no se puede eliminar."));
    }

    /** Not voided and not yet sold: no document, a draft, or one SUNAT rejected. */
    public function scopePorAtender(Builder $query): void
    {
        $query->where('pedidos.estado', EstadoPedido::Pendiente)->where(fn (Builder $w) => $w
            ->whereNull('pedidos.comprobante_id')
            ->orWhereHas('comprobante', fn (Builder $c) => $c
                ->whereNull('correlativo')->orWhere('estado', EstadoComprobante::Rechazado)));
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class);
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function cotizacion(): BelongsTo
    {
        return $this->belongsTo(Cotizacion::class);
    }

    public function comprobante(): BelongsTo
    {
        return $this->belongsTo(Comprobante::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PedidoItem::class)->orderBy('orden')->orderBy('id');
    }

    public function anticipos(): HasMany
    {
        return $this->hasMany(Comprobante::class, 'pedido_anticipo_id')->orderBy('id');
    }

    /** PED-000123 */
    public function getCodigoAttribute(): string
    {
        return 'PED-'.str_pad((string) $this->numero, 6, '0', STR_PAD_LEFT);
    }

    public function situacion(): EstadoPedido
    {
        if ($this->estado === EstadoPedido::Anulado) {
            return EstadoPedido::Anulado;
        }

        $c = $this->comprobante;

        return $c && $c->correlativo !== null && $c->estado !== EstadoComprobante::Rechazado
            ? EstadoPedido::Atendido : EstadoPedido::Pendiente;
    }

    /**
     * One document per order. A rejected one is fixed from itself ("Corregir y volver a emitir"),
     * never by converting the order again, which would sell it twice.
     */
    public function convertible(): bool
    {
        return $this->estado === EstadoPedido::Pendiente && $this->comprobante_id === null;
    }

    /** A draft or a sale must go first; a rejected document does not hold the order. */
    public function anulable(): bool
    {
        return $this->estado === EstadoPedido::Pendiente
            && ($this->comprobante_id === null || $this->comprobante->estado === EstadoComprobante::Rechazado)
            // Money already invoiced as an advance has to be credited or deducted first
            && ! $this->anticipos()->whereNotIn('estado', [EstadoComprobante::Rechazado, EstadoComprobante::Anulado])->exists();
    }

    public function convertidaEn(): ?string
    {
        $c = $this->comprobante;

        if (! $c) {
            return null;
        }

        return $c->tipo_comprobante->getLabel().' '.($c->correlativo ? $c->numero : 'en borrador')
            .(in_array($c->estado, [EstadoComprobante::Rechazado, EstadoComprobante::Anulado], true) ? " ({$c->estado->getLabel()})" : '');
    }

    public function etiquetaBitacora(): string
    {
        return "pedido {$this->codigo}";
    }
}
