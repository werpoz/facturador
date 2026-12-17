<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** Catálogo 20 SUNAT (los motivos que usa una guía de remisión remitente) */
enum MotivoTraslado: string implements HasLabel
{
    case Venta = '01';
    case Compra = '02';
    case TrasladoEntreEstablecimientos = '04';
    case Otros = '13';

    public function getLabel(): string
    {
        return match ($this) {
            self::Venta => 'Venta',
            self::Compra => 'Compra',
            self::TrasladoEntreEstablecimientos => 'Traslado entre establecimientos de la misma empresa',
            self::Otros => 'Otros',
        };
    }

    public function pideDescripcion(): bool
    {
        return $this === self::Otros;
    }
}
