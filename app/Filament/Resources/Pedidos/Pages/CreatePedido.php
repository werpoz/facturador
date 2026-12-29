<?php

namespace App\Filament\Resources\Pedidos\Pages;

use App\Filament\Resources\Pedidos\PedidoResource;
use App\Services\Pedidos\PedidoService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreatePedido extends CreateRecord
{
    protected static string $resource = PedidoResource::class;

    protected static bool $canCreateAnother = false;

    public function getTitle(): string
    {
        return 'Nuevo pedido';
    }

    protected function handleRecordCreation(array $data): Model
    {
        $items = $data['items'] ?? [];
        unset($data['items']);

        try {
            return app(PedidoService::class)->crear(Filament::getTenant(), $data, $items);
        } catch (ValidationException $e) {
            Notification::make()->danger()->title('No se pudo guardar')->body(collect($e->errors())->flatten()->implode(' '))->send();

            throw ValidationException::withMessages(collect($e->errors())
                ->mapWithKeys(fn ($mensajes, $campo) => ["data.{$campo}" => $mensajes])->all());
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Pedido guardado';
    }

    protected function getRedirectUrl(): string
    {
        return PedidoResource::getUrl('view', ['record' => $this->record]);
    }

    protected function getFormActions(): array
    {
        return [
            // Saving is final, so the button says it
            $this->getCreateFormAction()->label('Guardar pedido (no se podrá editar)'),
            $this->getCancelFormAction(),
        ];
    }
}
