<?php

namespace App\Filament\Backoffice\Resources\Pages;

use App\Filament\Backoffice\Resources\PlanResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManagePlanes extends ManageRecords
{
    protected static string $resource = PlanResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Nuevo plan')];
    }
}
