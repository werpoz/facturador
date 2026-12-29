<?php

namespace App\Filament\Resources\Pedidos\Pages;

use App\Filament\Resources\Pedidos\PedidoResource;
use Filament\Resources\Pages\ViewRecord;

class ViewPedido extends ViewRecord
{
    protected static string $resource = PedidoResource::class;

    public function getTitle(): string
    {
        return $this->record->codigo;
    }

    protected function getHeaderActions(): array
    {
        return PedidoResource::acciones();
    }
}
