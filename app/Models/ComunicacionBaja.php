<?php

namespace App\Models;

use App\Enums\EstadoBaja;
use App\Models\Concerns\RegistraBitacora;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Comunicación de baja (RA): le dice a SUNAT que una factura (o una nota de factura) queda anulada. */
class ComunicacionBaja extends Model
{
    use RegistraBitacora;

    public const TIPO_BAJA = 'baja';       // comunicación de baja: facturas y sus notas

    public const TIPO_RESUMEN = 'resumen'; // resumen diario con la boleta en estado "anulado"

    protected $table = 'comunicaciones_baja';

    protected array $bitacoraIgnorar = ['intentos', 'enviado_at', 'sunat_mensaje'];

    protected $fillable = [
        'empresa_id', 'tipo', 'comprobante_id', 'user_id', 'identificador', 'fecha_generacion', 'motivo',
        'estado', 'sunat_mensaje', 'intentos', 'enviado_at',
    ];

    protected function casts(): array
    {
        return [
            'estado' => EstadoBaja::class,
            'fecha_generacion' => 'date',
            'enviado_at' => 'datetime',
        ];
    }

    public function esResumen(): bool
    {
        return $this->tipo === self::TIPO_RESUMEN;
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function comprobante(): BelongsTo
    {
        return $this->belongsTo(Comprobante::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function etiquetaBitacora(): string
    {
        return ($this->esResumen() ? 'resumen diario de anulación' : 'comunicación de baja')." {$this->identificador}";
    }
}
