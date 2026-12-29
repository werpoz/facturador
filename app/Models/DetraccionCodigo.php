<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A good or service subject to detraction (SUNAT catalogue 54) and its rate. */
class DetraccionCodigo extends Model
{
    protected $table = 'detraccion_codigos';

    protected $fillable = ['codigo', 'descripcion', 'porcentaje', 'activo'];

    protected function casts(): array
    {
        return ['porcentaje' => 'decimal:3', 'activo' => 'boolean'];
    }

    /** @return array<string, string> active codes for a select */
    public static function opciones(): array
    {
        return static::query()->where('activo', true)->orderBy('codigo')->get()
            ->mapWithKeys(fn (self $c) => [$c->codigo => "{$c->codigo} - {$c->descripcion} (".(float) $c->porcentaje.'%)'])
            ->all();
    }
}
