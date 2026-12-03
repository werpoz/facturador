<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** Situación de pago de una compra: cuánto le debemos todavía al proveedor. */
enum EstadoCompra: string implements HasColor, HasLabel
{
    case Pendiente = 'pendiente';   // a crédito, sin pagos
    case Parcial = 'parcial';       // pagada en parte
    case Pagada = 'pagada';
    case Anulada = 'anulada';       // registrada por error: ya no suma stock ni deuda

    public function getLabel(): string
    {
        return match ($this) {
            self::Pendiente => 'Por pagar',
            self::Parcial => 'Pago parcial',
            self::Pagada => 'Pagada',
            self::Anulada => 'Anulada',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pendiente => 'warning',
            self::Parcial => 'info',
            self::Pagada => 'success',
            self::Anulada => 'gray',
        };
    }

    /** Estados que todavía tienen deuda con el proveedor */
    public static function conSaldo(): array
    {
        return [self::Pendiente, self::Parcial];
    }
}
