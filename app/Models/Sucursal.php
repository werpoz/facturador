<?php

namespace App\Models;

use App\Models\Concerns\RegistraBitacora;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Sucursal extends Model
{
    use RegistraBitacora;

    protected $table = 'sucursales';

    protected $fillable = [
        'empresa_id', 'nombre', 'codigo_establecimiento', 'direccion', 'ubigeo',
        'departamento', 'provincia', 'distrito', 'activo',
    ];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    protected static function booted(): void
    {
        // Con series amarradas ya hay comprobantes (o los habrá) con esta dirección: se desactiva, no se borra
        static::deleting(function (Sucursal $s) {
            if ($s->series()->exists()) {
                throw new \LogicException("La sucursal \"{$s->nombre}\" tiene series asignadas: no se puede eliminar. Desactívala.");
            }
        });
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function series(): HasMany
    {
        return $this->hasMany(Serie::class);
    }

    public function etiquetaBitacora(): string
    {
        return "sucursal {$this->nombre}";
    }
}
