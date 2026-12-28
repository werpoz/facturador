<?php

namespace App\Filament\Resources\GuiasRemision\Pages;

use App\Enums\EstadoComprobante;
use App\Enums\Permiso;
use App\Filament\Resources\GuiasRemision\GuiaRemisionResource;
use App\Models\GuiaRemision;
use App\Services\Facturacion\GuiaService;
use App\Support\Permisos;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Validation\ValidationException;

class ViewGuiaRemision extends ViewRecord
{
    protected static string $resource = GuiaRemisionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('imprimir')
                ->label('Imprimir')
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->url(fn (GuiaRemision $record) => route('guias.imprimir', $record))
                ->openUrlInNewTab(),
            Action::make('reintentar')
                ->label('Reintentar envío')
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->visible(fn (GuiaRemision $record) => $record->estado === EstadoComprobante::Error && Permisos::puedePorRol(Permiso::EmitirVentas))
                ->requiresConfirmation()
                ->modalDescription('Se vuelve a enviar con el mismo número de guía.')
                ->action(function (GuiaRemision $record) {
                    try {
                        app(GuiaService::class)->emitir($record);
                        Notification::make()->title('Guía en cola para enviarse')->success()->send();
                    } catch (ValidationException $e) {
                        Notification::make()->title('No se pudo reintentar')->body(collect($e->errors())->flatten()->implode(' '))->danger()->send();
                    }
                    $this->refreshFormData(['estado', 'sunat_mensaje']);
                }),
        ];
    }
}
