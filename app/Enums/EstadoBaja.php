<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;

enum EstadoBaja: string implements HasColor, HasIcon, HasLabel
{
    case Pendiente = 'pendiente';   // por enviar, o enviada y esperando la respuesta de SUNAT
    case Aceptada = 'aceptada';
    case Rechazada = 'rechazada';
    case Error = 'error';           // falló la comunicación (se reintenta)

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pendiente => 'warning',
            self::Aceptada => 'success',
            self::Rechazada, self::Error => 'danger',
        };
    }

    public function getIcon(): string
    {
        return match ($this) {
            self::Pendiente => 'heroicon-o-clock',
            self::Aceptada => 'heroicon-o-check-circle',
            self::Rechazada => 'heroicon-o-x-circle',
            self::Error => 'heroicon-o-exclamation-triangle',
        };
    }

    /** Todavía hay algo que hacer con ella (enviarla o esperar la respuesta). */
    public function enCurso(): bool
    {
        return in_array($this, [self::Pendiente, self::Error], true);
    }
}
