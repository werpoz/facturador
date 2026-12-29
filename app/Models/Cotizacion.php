<?php

namespace App\Models;

use App\Enums\EstadoComprobante;
use App\Enums\EstadoCotizacion;
use App\Enums\EstadoPedido;
use App\Enums\Moneda;
use App\Exceptions\CotizacionInmutable;
use App\Models\Concerns\RegistraBitacora;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** A saved quote never changes: a new one is issued, with a new number. */
class Cotizacion extends Model
{
    use RegistraBitacora;

    protected $table = 'cotizaciones';

    private const MUTABLE = ['estado', 'comprobante_id', 'updated_at'];

    protected $fillable = [
        'empresa_id', 'sucursal_id', 'cliente_id', 'numero', 'fecha', 'valida_hasta', 'moneda',
        'op_gravadas', 'op_exoneradas', 'op_inafectas', 'op_gratuitas', 'igv_gratuitas', 'igv', 'total',
        'estado', 'basada_en_id', 'comprobante_id', 'observaciones', 'user_id',
    ];

    protected function casts(): array
    {
        return [
            'estado' => EstadoCotizacion::class,
            'moneda' => Moneda::class,
            'fecha' => 'date',
            'valida_hasta' => 'date',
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
        static::updating(function (Cotizacion $c) {
            if (array_diff(array_keys($c->getDirty()), self::MUTABLE) !== []) {
                throw new CotizacionInmutable("La cotización {$c->codigo} no se puede modificar: genera una nueva.");
            }
        });
        static::deleting(fn (Cotizacion $c) => throw new CotizacionInmutable("La cotización {$c->codigo} no se puede eliminar."));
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

    public function comprobante(): BelongsTo
    {
        return $this->belongsTo(Comprobante::class);
    }

    public function basadaEn(): BelongsTo
    {
        return $this->belongsTo(self::class, 'basada_en_id');
    }

    /** The order that took this quote, unless it was voided. */
    public function pedidoVigente(): HasOne
    {
        return $this->hasOne(Pedido::class)->where('estado', '!=', EstadoPedido::Anulado);
    }

    public function items(): HasMany
    {
        return $this->hasMany(CotizacionItem::class)->orderBy('orden')->orderBy('id');
    }

    /** COT-000123 */
    public function getCodigoAttribute(): string
    {
        return 'COT-'.str_pad((string) $this->numero, 6, '0', STR_PAD_LEFT);
    }

    public function vencida(): bool
    {
        return $this->valida_hasta->lt(today());
    }

    public function situacion(): EstadoCotizacion
    {
        return match (true) {
            $this->comprobante_id !== null || $this->pedidoVigente !== null => EstadoCotizacion::Convertida,
            $this->estado === EstadoCotizacion::Pendiente && $this->vencida() => EstadoCotizacion::Vencida,
            default => $this->estado,
        };
    }

    public function convertible(): bool
    {
        return $this->comprobante_id === null && $this->estado === EstadoCotizacion::Pendiente && $this->pedidoVigente === null;
    }

    /** What the quote turned into: an order, or a document, e.g. "Boleta de venta B001-00000001"; null if not converted. */
    public function convertidaEn(): ?string
    {
        $c = $this->comprobante;
        if (! $c) {
            return $this->pedidoVigente ? "Pedido {$this->pedidoVigente->codigo}" : null;
        }

        return $c->tipo_comprobante->getLabel().' '.($c->correlativo ? $c->numero : 'en borrador')
            // A voided or rejected document matters: the quote did not end in a sale
            .(in_array($c->estado, [EstadoComprobante::Rechazado, EstadoComprobante::Anulado], true) ? " ({$c->estado->getLabel()})" : '');
    }

    public function etiquetaBitacora(): string
    {
        return "cotización {$this->codigo}";
    }
}
