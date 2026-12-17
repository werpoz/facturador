<?php

namespace App\Filament\Resources\GuiasRemision\Pages;

use App\Filament\Resources\GuiasRemision\GuiaRemisionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListGuiasRemision extends ListRecords
{
    protected static string $resource = GuiaRemisionResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Nueva guía de remisión')];
    }
}
