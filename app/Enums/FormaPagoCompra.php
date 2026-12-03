<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum FormaPagoCompra: string implements HasLabel
{
    case Contado = 'contado';   // se paga al recibir: la compra nace pagada
    case Credito = 'credito';   // se paga después: queda en cuentas por pagar

    public function getLabel(): string
    {
        return match ($this) {
            self::Contado => 'Contado',
            self::Credito => 'Crédito',
        };
    }
}
