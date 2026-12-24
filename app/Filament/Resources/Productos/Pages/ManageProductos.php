<?php

namespace App\Filament\Resources\Productos\Pages;

use App\Filament\Resources\Productos\ProductoResource;
use App\Filament\Concerns\AccionesImportar;
use App\Services\Importacion\ImportadorProductos;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageProductos extends ManageRecords
{
    use AccionesImportar;

    protected static string $resource = ProductoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ...$this->accionesImportar(ImportadorProductos::class),
            CreateAction::make(),
        ];
    }
}
