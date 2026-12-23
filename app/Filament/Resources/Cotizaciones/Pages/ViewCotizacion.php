<?php

namespace App\Filament\Resources\Cotizaciones\Pages;

use App\Filament\Resources\Cotizaciones\CotizacionResource;
use Filament\Resources\Pages\ViewRecord;

class ViewCotizacion extends ViewRecord
{
    protected static string $resource = CotizacionResource::class;

    public function getTitle(): string
    {
        return $this->record->codigo;
    }

    protected function getHeaderActions(): array
    {
        return [
            CotizacionResource::accionVistaPrevia()->iconButton(false)->button()->color('gray'),
            ...CotizacionResource::acciones(),
        ];
    }
}
