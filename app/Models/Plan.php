<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Plan extends Model
{
    protected $table = 'planes';

    protected $fillable = ['nombre', 'limite_documentos', 'limite_usuarios', 'precio', 'precio_excedente', 'activo'];

    protected function casts(): array
    {
        return ['precio' => 'decimal:2', 'precio_excedente' => 'decimal:4', 'activo' => 'boolean'];
    }
}
