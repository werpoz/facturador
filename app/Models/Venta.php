<?php

namespace App\Models;

use App\Enums\EstadoComprobante;
use App\Enums\EstadoVenta;
use App\Enums\Moneda;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class Venta extends Model
{
    protected $fillable = [
        'empresa_id', 'cliente_id', 'numero', 'fecha', 'moneda',
        'total', 'acreditado', 'debitado', 'neto', 'estado',
        'comprobante_principal_id', 'user_id',
    ];

    protected function casts(): array
    {
        return [
            'estado' => EstadoVenta::class,
            'moneda' => Moneda::class,
            'fecha' => 'date',
            'total' => 'decimal:2',
            'acreditado' => 'decimal:2',
            'debitado' => 'decimal:2',
            'neto' => 'decimal:2',
        ];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Todos los comprobantes de la venta: el original y sus notas de crédito/débito */
    public function comprobantes(): HasMany
    {
        return $this->hasMany(Comprobante::class)->orderBy('id');
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(Pago::class)->orderBy('id');
    }

    /** Payments that count: voided ones are only history. */
    public function pagosVigentes(): Collection
    {
        return $this->pagos->whereNull('anulado_at')->values();
    }

    /**
     * What an administrator may void by hand. Money taken at issue only once the sale is annulled,
     * since a cash sale has no screen to record it again.
     *
     * @return Collection<int, Pago>
     */
    public function pagosAnulables(): Collection
    {
        return $this->estado === EstadoVenta::Anulada ? $this->pagosVigentes() : $this->cobrosVigentes();
    }

    /** Payments recorded after the sale (not at the point of sale): these can be voided. */
    public function cobrosVigentes(): Collection
    {
        return $this->pagosVigentes()->whereNotNull('fecha')->values();
    }

    public function pagado(): BigDecimal
    {
        return $this->pagosVigentes()
            ->reduce(fn (BigDecimal $total, Pago $pago) => $total->plus($pago->monto), BigDecimal::zero())
            ->toScale(2);
    }

    /** A credit sale whose document is issued and still stands. */
    public function porCobrar(): bool
    {
        $principal = $this->principal;

        return $principal !== null
            && $principal->forma_pago === 'Credito'
            && $principal->correlativo !== null
            && ! in_array($principal->estado, [EstadoComprobante::Rechazado, EstadoComprobante::Anulado], true)
            && $this->estado !== EstadoVenta::Anulada;
    }

    public function saldo(): BigDecimal
    {
        // The detraction is paid into the Banco de la Nación account, not collected with the sale
        $saldo = BigDecimal::of($this->neto)->minus($this->pagado())->minus($this->principal?->detraccion_retenido ?? 0);

        return ($this->porCobrar() && $saldo->isPositive() ? $saldo : BigDecimal::zero())->toScale(2);
    }

    /** The order this sale was collected through, either as an advance or as its final document. */
    public function pedidoRelacionado(): ?Pedido
    {
        return $this->principal?->pedidoDelAnticipo ?? $this->principal?->pedido;
    }

    /** "Anticipo de PED-000005": tells apart the two kinds of sale an order produces. */
    public function origen(): ?string
    {
        $pedido = $this->pedidoRelacionado();

        return $pedido
            ? ($this->principal->es_anticipo ? 'Anticipo' : 'Comprobante final')." de {$pedido->codigo}"
            : null;
    }

    /**
     * The schedule with what is still owed on each instalment. Payments and credit notes cover the oldest first.
     *
     * @return Collection<int, array{numero: int, fecha: Carbon, monto: string, saldo: string, vencida: bool}>
     */
    public function cuotas(): Collection
    {
        if (! $this->porCobrar()) {
            return collect();
        }

        $cubierto = $this->pagado()->plus($this->acreditado);

        return $this->principal->cronograma()->map(function (array $cuota, int $i) use (&$cubierto) {
            $monto = BigDecimal::of($cuota['monto'])->toScale(2);
            $abonado = $cubierto->isGreaterThan($monto) ? $monto : $cubierto;
            $cubierto = $cubierto->minus($abonado);
            $saldo = $monto->minus($abonado)->toScale(2);

            return [
                'numero' => $i + 1,
                'fecha' => $cuota['fecha'],
                'monto' => (string) $monto,
                'saldo' => (string) $saldo,
                'vencida' => $saldo->isPositive() && $cuota['fecha']->lt(today()),
            ];
        });
    }

    public function tieneCuotasVencidas(): bool
    {
        return $this->cuotas()->contains('vencida', true);
    }

    /** Sales that still owe money (SQL counterpart of saldo() > 0). */
    public function scopePorCobrar(Builder $query): Builder
    {
        return $query
            ->where('ventas.estado', '!=', EstadoVenta::Anulada)
            ->whereHas('principal', fn (Builder $c) => $c
                ->where('forma_pago', 'Credito')
                ->whereNotNull('correlativo')
                ->whereNotIn('estado', [EstadoComprobante::Rechazado, EstadoComprobante::Anulado]))
            // Rounded: SQLite adds decimals as floating point
            ->whereRaw('round(ventas.neto - (select coalesce(sum(monto), 0) from pagos where pagos.venta_id = ventas.id and pagos.anulado_at is null)'
                .' - (select coalesce(sum(detraccion_retenido), 0) from comprobantes where comprobantes.id = ventas.comprobante_principal_id), 2) > 0');
    }

    /** La factura o boleta vigente de la venta */
    public function principal(): BelongsTo
    {
        return $this->belongsTo(Comprobante::class, 'comprobante_principal_id');
    }

    /** V-000123 */
    public function getCodigoAttribute(): string
    {
        return 'V-'.str_pad((string) $this->numero, 6, '0', STR_PAD_LEFT);
    }
}
