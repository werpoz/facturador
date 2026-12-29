<?php

namespace App\Filament\Backoffice\Resources\Pages;

use App\Filament\Backoffice\Resources\DetraccionCodigoResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageDetraccionCodigos extends ManageRecords
{
    protected static string $resource = DetraccionCodigoResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Nuevo plan')];
    }
}
