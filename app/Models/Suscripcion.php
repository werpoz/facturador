<?php

namespace App\Models;

use App\Enums\AlExceder;
use App\Models\Concerns\RegistraBitacora;
use App\Services\Plataforma\ControlPlan;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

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
