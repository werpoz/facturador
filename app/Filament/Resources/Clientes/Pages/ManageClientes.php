<?php

namespace App\Filament\Resources\Clientes\Pages;

use App\Filament\Concerns\AccionesImportar;
use App\Filament\Resources\Clientes\ClienteResource;
use App\Services\Importacion\ImportadorClientes;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageClientes extends ManageRecords
{
    use AccionesImportar;

    protected static string $resource = ClienteResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ...$this->accionesImportar(ImportadorClientes::class),
            CreateAction::make(),
        ];
    }
}
