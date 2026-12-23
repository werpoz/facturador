<?php

namespace App\Filament\Resources\Plataforma\Pages;

use App\Filament\Resources\Plataforma\ClientePlataformaResource;
use Filament\Resources\Pages\ListRecords;

class ListClientesPlataforma extends ListRecords
{
    protected static string $resource = ClientePlataformaResource::class;

    protected static ?string $title = 'Empresas y pagos';
}
