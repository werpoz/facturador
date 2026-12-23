<?php

namespace App\Filament\Resources\Plataforma\Pages;

use App\Filament\Resources\Plataforma\PlanResource;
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
