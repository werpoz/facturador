<?php

namespace App\Filament\Resources\Compras\Pages;

use App\Filament\Resources\Compras\CompraResource;
use App\Services\Compras\CompraService;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateCompra extends CreateRecord
{
    protected static string $resource = CompraResource::class;

    protected static bool $canCreateAnother = false;

    public function getTitle(): string
    {
        return 'Registrar compra';
    }

    /** Los montos, el stock y el pago los arma el servicio, no el formulario */
    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(CompraService::class)->registrar(Filament::getTenant(), $data);
        } catch (ValidationException $e) {
            // Mostrar cada error junto a su campo del formulario
            throw ValidationException::withMessages(collect($e->errors())
                ->mapWithKeys(fn ($mensajes, $campo) => ["data.{$campo}" => $mensajes])
                ->all());
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Compra registrada';
    }

    protected function getRedirectUrl(): string
    {
        return CompraResource::getUrl('view', ['record' => $this->record]);
    }
}
