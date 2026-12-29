<?php

namespace App\Models;

use App\Exceptions\ComprobanteInmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Cuota extends Model
{
    protected $table = 'comprobante_cuotas';

    protected $fillable = ['comprobante_id', 'monto', 'fecha'];

    protected function casts(): array
    {
        return ['monto' => 'decimal:2', 'fecha' => 'date'];
    }

    /** The schedule of an issued document is part of what was declared: it cannot change. */
    protected static function booted(): void
    {
        $proteger = function (Cuota $cuota) {
            if (Comprobante::estaProtegido()
                && Comprobante::query()->whereKey($cuota->comprobante_id)->value('correlativo') !== null) {
                throw new ComprobanteInmutable('El comprobante ya fue emitido: sus cuotas no se pueden modificar.');
            }
        };

        static::saving($proteger);
        static::deleting($proteger);
    }

    public function comprobante(): BelongsTo
    {
        return $this->belongsTo(Comprobante::class);
    }
}
