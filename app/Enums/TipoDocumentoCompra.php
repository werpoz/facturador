<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** Documento que entrega el proveedor (códigos del Catálogo 10 de SUNAT; "otro" para lo informal). */
enum TipoDocumentoCompra: string implements HasLabel
{
    case Factura = '01';
    case Boleta = '03';
    case Ticket = '12';
    case Otro = '00';

    public function getLabel(): string
    {
        return match ($this) {
            self::Factura => 'Factura',
            self::Boleta => 'Boleta de venta',
            self::Ticket => 'Ticket',
            self::Otro => 'Otro (nota de venta, recibo…)',
        };
    }
}
