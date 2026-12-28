<?php

namespace App\Models;

use App\Enums\TipoComprobante;
use App\Models\Concerns\RegistraBitacora;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class Serie extends Model
{
    use RegistraBitacora;

    protected array $bitacoraIgnorar = ['correlativo'];

    protected $table = 'series';

    protected $fillable = ['empresa_id', 'sucursal_id', 'tipo_comprobante', 'serie', 'correlativo', 'activo'];

    protected function casts(): array
    {
        return [
            'tipo_comprobante' => TipoComprobante::class,
            'correlativo' => 'integer',
            'activo' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Toda serie pertenece a una sucursal: sin elegir una, queda en la principal
        static::creating(function (Serie $serie) {
            if (! $serie->sucursal_id) {
                $serie->sucursal_id = Empresa::findOrFail($serie->empresa_id)->sucursalPrincipal()->id;
            }
        });

        // Tipo y serie identifican comprobantes ya emitidos: con historial no cambian
        static::updating(function (Serie $serie) {
            if (($serie->isDirty('serie') || $serie->isDirty('tipo_comprobante')) && $serie->tieneComprobantes()) {
                throw new \LogicException("La serie {$serie->getOriginal('serie')} ya tiene comprobantes: no se puede cambiar. Desactívala y crea otra.");
            }
        });

        // Una serie usada ya respalda comprobantes: solo se puede borrar si nunca emitió nada
        static::deleting(function (Serie $serie) {
            if ($serie->tieneComprobantes()) {
                throw new \LogicException("La serie {$serie->serie} ya tiene comprobantes: no se puede eliminar. Desactívala.");
            }
        });
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class);
    }

    public function tieneComprobantes(): bool
    {
        return Comprobante::query()->where('serie_id', $this->id)->exists()
            || GuiaRemision::query()->where('serie_id', $this->id)->exists();
    }

    /** Sales documents and dispatch guides of this series: numbered ones, or drafts still without a number. */
    public function totalDocumentos(bool $emitidos): int
    {
        $filtro = $emitidos ? 'whereNotNull' : 'whereNull';

        return Comprobante::query()->where('serie_id', $this->id)->{$filtro}('correlativo')->count()
            + GuiaRemision::query()->where('serie_id', $this->id)->{$filtro}('correlativo')->count();
    }

    /**
     * Reserva el siguiente correlativo de forma segura (sin saltos ni duplicados)
     * aunque dos cajeros emitan al mismo tiempo. Debe llamarse dentro de una transacción.
     */
    public function siguienteCorrelativo(): int
    {
        return DB::transaction(function () {
            $serie = static::query()->lockForUpdate()->findOrFail($this->id);
            $serie->increment('correlativo');

            return $serie->correlativo;
        });
    }

    public function etiquetaBitacora(): string
    {
        return "serie {$this->serie}";
    }
}
