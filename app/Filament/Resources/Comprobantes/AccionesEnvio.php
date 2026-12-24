<?php

namespace App\Filament\Resources\Comprobantes;

use App\Models\Comprobante;
use App\Notifications\EnvioComprobante;
use App\Services\Comprobantes\CompartirComprobante;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Notification as Correo;
use Throwable;

/** Actions to hand an issued document to the customer; used in the list and the detail page. */
class AccionesEnvio
{
    public static function todas(): array
    {
        $compartir = fn () => app(CompartirComprobante::class);

        return [
            Action::make('enviarCorreo')
                ->label('Enviar por correo')
                ->icon(Heroicon::OutlinedEnvelope)
                ->color('gray')
                ->visible(fn (Comprobante $record) => $compartir()->disponible($record))
                ->fillForm(fn (Comprobante $record) => ['email' => $record->cliente?->email])
                ->schema([TextInput::make('email')->label('Correo del cliente')->email()->required()])
                ->modalSubmitActionLabel('Enviar')
                ->action(function (Comprobante $record, array $data) use ($compartir) {
                    try {
                        Correo::route('mail', $data['email'])
                            ->notify(new EnvioComprobante($record, $compartir()->enlace($record)));
                    } catch (Throwable $e) {
                        report($e);
                        Notification::make()->danger()->title('No se pudo enviar el correo')->body('Vuelve a intentar en unos minutos.')->send();

                        return;
                    }
                    Notification::make()->success()->title("Enviado a {$data['email']}")->send();
                }),
            Action::make('whatsapp')
                ->label('Enviar por WhatsApp')
                ->icon(Heroicon::OutlinedChatBubbleLeftRight)
                ->color('gray')
                ->visible(fn (Comprobante $record) => $compartir()->disponible($record))
                ->url(fn (Comprobante $record) => $compartir()->whatsapp($record))
                ->openUrlInNewTab(),
        ];
    }
}
