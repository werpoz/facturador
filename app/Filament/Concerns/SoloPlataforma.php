<?php

namespace App\Filament\Concerns;

use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

/** Screens of the platform owner (superadmin), independent of the current company. */
trait SoloPlataforma
{
    public static function esSuperadmin(): bool
    {
        return (bool) auth()->user()?->es_superadmin;
    }

    public static function canViewAny(): bool
    {
        return static::esSuperadmin();
    }

    public static function canCreate(): bool
    {
        return static::esSuperadmin();
    }

    public static function canEdit(Model $record): bool
    {
        return static::esSuperadmin();
    }

    public static function canDelete(Model $record): bool
    {
        return static::esSuperadmin();
    }

    // Filament 4 asks this, not canDelete(), for DeleteAction
    public static function getDeleteAuthorizationResponse(Model $record): Response
    {
        return static::canDelete($record) ? Response::allow() : Response::deny();
    }
}
