<?php

namespace App\Filament\Resources\Compras\Pages;

use App\Enums\EstadoCompra;
use App\Enums\Permiso;
use App\Filament\Resources\Compras\CompraResource;
use App\Models\Compra;
use App\Services\Compras\CompraService;
use App\Support\Permisos;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Validation\ValidationException;

class ViewCompra extends ViewRecord
{
    protected static string $resource = CompraResource::class;

    public function getTitle(): string
    {
        return "Compra {$this->record->documento}";
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('anular')
                ->label('Anular compra')
                ->color('danger')
                ->visible(fn (Compra $record) => Permisos::puede(Permiso::GestionarCompras) && $record->estado !== EstadoCompra::Anulada)
                ->requiresConfirmation()
                ->modalDescription('Se retira del stock lo que sumó esta compra y deja de figurar como deuda. Úsalo solo si se registró por error.')
                ->schema([
                    Textarea::make('motivo')->label('Motivo')->required()->maxLength(255),
                ])
                ->action(fn (Compra $record, array $data, Action $action) => $this->ejecutar(
                    $action,
                    fn () => app(CompraService::class)->anular($record, $data['motivo']),
                    'Compra anulada',
                )),
        ];
    }

    /** Corre una operación del servicio y muestra su error de negocio en una notificación */
    protected function ejecutar(Action $action, callable $operacion, string $exito): void
    {
        try {
            $operacion();
        } catch (ValidationException $e) {
            Notification::make()->danger()->title('No se pudo completar')->body(collect($e->errors())->flatten()->join(' '))->send();
            $action->halt();
        }

        Notification::make()->success()->title($exito)->send();
        $this->record->refresh();
    }
}
