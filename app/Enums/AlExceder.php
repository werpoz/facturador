<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** What happens when a company goes over its monthly document limit. */
enum AlExceder: string implements HasLabel
{
    case Bloquear = 'bloquear';
    case Cobrar = 'cobrar';

    public function getLabel(): string
    {
        return match ($this) {
            self::Bloquear => 'Dejar en solo lectura',
            self::Cobrar => 'Permitir y cobrar el excedente',
        };
    }
}
