<?php

namespace App\Filament\Backoffice\Resources\Pages;

use App\Filament\Backoffice\Resources\AccionesCliente;
use App\Filament\Backoffice\Resources\ClientePlataformaResource;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

class ViewClientePlataforma extends ViewRecord
{
    protected static string $resource = ClientePlataformaResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->getRecord()->razon_social;
    }

    protected function getHeaderActions(): array
    {
        return [
            ClientePlataformaResource::accionPago(),
            ClientePlataformaResource::accionSuscripcion(),
            AccionesCliente::anularPago(),
            AccionesCliente::editar(),
            AccionesCliente::agregarAdmin(),
            AccionesCliente::reenviarAcceso(),
            AccionesCliente::suspender(),
            AccionesCliente::reactivar(),
        ];
    }
}
