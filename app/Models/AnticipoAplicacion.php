<?php

namespace App\Models;

use App\Enums\TipoAfectacionIgv;
use App\Exceptions\ComprobanteInmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One advance deducted on a document. */
class AnticipoAplicacion extends Model
{
    protected $table = 'anticipo_aplicaciones';

    protected $fillable = ['comprobante_id', 'anticipo_id', 'tipo_afectacion_igv', 'valor', 'igv', 'total'];

    protected function casts(): array
    {
        return [
            'tipo_afectacion_igv' => TipoAfectacionIgv::class,
            'valor' => 'decimal:2',
            'igv' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        $proteger = function (AnticipoAplicacion $a) {
            if (Comprobante::estaProtegido()
                && Comprobante::query()->whereKey($a->comprobante_id)->value('correlativo') !== null) {
                throw new ComprobanteInmutable('El comprobante ya fue emitido: sus anticipos no se pueden modificar.');
            }
        };

        static::saving($proteger);
        static::deleting($proteger);
    }

    public function comprobante(): BelongsTo
    {
        return $this->belongsTo(Comprobante::class);
    }

    public function anticipo(): BelongsTo
    {
        return $this->belongsTo(Comprobante::class, 'anticipo_id');
    }
}
