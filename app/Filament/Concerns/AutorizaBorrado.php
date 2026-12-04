<?php

namespace App\Filament\Concerns;

use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

/**
 * Filament 4 no consulta canDelete() para mostrar o ejecutar DeleteAction: pregunta a
 * getDeleteAuthorizationResponse() y, sin Policy, permite. Esto hace que el permiso se aplique.
 * Úsalo solo en recursos que definen su propio canDelete().
 */
trait AutorizaBorrado
{
    public static function getDeleteAuthorizationResponse(Model $record): Response
    {
        return static::canDelete($record) ? Response::allow() : Response::deny();
    }
}
