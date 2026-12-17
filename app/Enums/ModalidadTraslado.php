<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** Catálogo 18 SUNAT */
enum ModalidadTraslado: string implements HasLabel
{
    case Publico = '01';
    case Privado = '02';

    public function getLabel(): string
    {
        return match ($this) {
            self::Publico => 'Transporte público (lo lleva una empresa de transporte)',
            self::Privado => 'Transporte privado (vehículo y conductor propios)',
        };
    }
}
