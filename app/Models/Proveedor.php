<?php

namespace App\Models;

use App\Enums\TipoDocumentoIdentidad;
use App\Models\Concerns\RegistraBitacora;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A quién le compra la empresa. */
class Proveedor extends Model
{
    use RegistraBitacora;

    protected $table = 'proveedores';

    protected $fillable = [
        'empresa_id', 'tipo_documento', 'numero_documento', 'razon_social',
        'direccion', 'email', 'telefono',
    ];

    protected function casts(): array
    {
        return [
            'tipo_documento' => TipoDocumentoIdentidad::class,
        ];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function compras(): HasMany
    {
        return $this->hasMany(Compra::class);
    }

    public function getEtiquetaAttribute(): string
    {
        return "{$this->numero_documento} - {$this->razon_social}";
    }

    public function etiquetaBitacora(): string
    {
        return "proveedor {$this->numero_documento} {$this->razon_social}";
    }
}
