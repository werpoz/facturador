<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** Only Pendiente and Anulado are stored; Atendido is derived from the sales document. */
enum EstadoPedido: string implements HasColor, HasLabel
{
    case Pendiente = 'pendiente';
    case Atendido = 'atendido';
    case Anulado = 'anulado';

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pendiente => 'info',
            self::Atendido => 'success',
            self::Anulado => 'gray',
        };
    }
}
