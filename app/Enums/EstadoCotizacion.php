<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** Only Pendiente, Rechazada and Reemplazada are stored; Vencida and Convertida are derived. */
enum EstadoCotizacion: string implements HasColor, HasLabel
{
    case Pendiente = 'pendiente';
    case Vencida = 'vencida';
    case Convertida = 'convertida';
    case Rechazada = 'rechazada';
    case Reemplazada = 'reemplazada';

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pendiente => 'info',
            self::Vencida => 'warning',
            self::Convertida => 'success',
            self::Rechazada => 'danger',
            self::Reemplazada => 'gray',
        };
    }
}
