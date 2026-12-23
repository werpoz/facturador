<?php

namespace App\Filament\Backoffice\Widgets;

use App\Filament\Backoffice\Resources\ClientePlataformaResource;
use App\Services\Plataforma\ResumenPlataforma;
use Filament\Widgets\Widget;

class PorAtender extends Widget
{
    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.plataforma.por-atender';

    protected function getViewData(): array
    {
        return [
            'clientes' => app(ResumenPlataforma::class)->porAtender(),
            'url' => fn (int $id) => ClientePlataformaResource::getUrl('view', ['record' => $id]),
        ];
    }
}
