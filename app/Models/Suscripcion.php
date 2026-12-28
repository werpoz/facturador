<?php

namespace App\Models;

use App\Enums\AlExceder;
use App\Models\Concerns\RegistraBitacora;
use App\Services\Plataforma\ControlPlan;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class Suscripcion extends Model
{
    use RegistraBitacora;

    protected $table = 'suscripciones';

    protected $fillable = [
        'empresa_id', 'plan_id', 'limite_documentos', 'limite_usuarios',
        'precio', 'precio_excedente', 'al_exceder', 'inicio', 'vence',
    ];

    protected function casts(): array
    {
        return [
            'al_exceder' => AlExceder::class,
            'precio' => 'decimal:2',
            'precio_excedente' => 'decimal:4',
            'inicio' => 'date',
            'vence' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::saved(fn () => ControlPlan::olvidar());
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(PagoSuscripcion::class);
    }

    public function vencida(): bool
    {
        return $this->vence->lt(today());
    }

    /** Records a manual payment; paid months extend from the expiry date, or from today if lapsed. */
    public function registrarPago(string|float $monto, int $meses, ?string $nota = null): PagoSuscripcion
    {
        return DB::transaction(function () use ($monto, $meses, $nota) {
            $actual = static::query()->lockForUpdate()->findOrFail($this->id);

            $venceAnterior = null;
            if ($meses > 0) {
                $venceAnterior = $actual->vence;
                $desde = $actual->vencida() ? today() : $actual->vence;
                $actual->update(['vence' => $desde->copy()->addMonthsNoOverflow($meses)]);
                $this->vence = $actual->vence;
            }

            return $actual->pagos()->create([
                'fecha' => today(), 'monto' => $monto, 'meses' => $meses, 'nota' => $nota, 'user_id' => auth()->id(),
                'vence_anterior' => $venceAnterior,
            ]);
        });
    }

    /**
     * Payments that can be voided: any that did not extend the expiry, and of those that did only the latest,
     * so the expiry date can be restored exactly.
     */
    public function pagosAnulables(): Collection
    {
        $vigentes = $this->pagos()->whereNull('anulado_at')->latest('id')->get();
        $ultimoConMeses = $vigentes->firstWhere('meses', '>', 0)?->id;

        return $vigentes->filter(fn (PagoSuscripcion $p) => $p->meses === 0 || $p->id === $ultimoConMeses)->values();
    }

    public function anularPago(int $pagoId, string $motivo): void
    {
        DB::transaction(function () use ($pagoId, $motivo) {
            $actual = static::query()->lockForUpdate()->findOrFail($this->id);
            $pago = $actual->pagosAnulables()->firstOrFail('id', $pagoId);

            if ($pago->meses > 0) {
                // Payments recorded before the previous date was kept: take the months back
                $actual->update(['vence' => $pago->vence_anterior ?? $actual->vence->copy()->subMonthsNoOverflow($pago->meses)]);
                $this->vence = $actual->vence;
            }

            $pago->update(['anulado_at' => now(), 'anulado_motivo' => $motivo]);
        });
    }

    /** First day of the monthly period that contains $fecha, counted from the start date. */
    public function inicioDelPeriodo(?Carbon $fecha = null): Carbon
    {
        $fecha = ($fecha ?? today())->copy()->startOfDay();
        $meses = max(0, (int) $this->inicio->diffInMonths($fecha));

        // Always add to the original date so a start on the 31st does not drift
        while ($meses > 0 && $this->inicio->copy()->addMonthsNoOverflow($meses)->gt($fecha)) {
            $meses--;
        }
        while ($this->inicio->copy()->addMonthsNoOverflow($meses + 1)->lte($fecha)) {
            $meses++;
        }

        return $this->inicio->copy()->addMonthsNoOverflow($meses);
    }

    public function etiquetaBitacora(): string
    {
        return "suscripción de {$this->empresa->razon_social}";
    }
}
