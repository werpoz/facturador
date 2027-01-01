<?php

namespace App\Filament\Concerns;

use App\Enums\TipoDocumentoIdentidad;
use App\Services\Documentos\ConsultaDocumento;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use RuntimeException;

/** The magnifying glass next to a DNI or RUC field. */
class BuscarDocumento
{
    /**
     * @param  string  $campo  field that holds the number
     * @param  Closure(Get): ?TipoDocumentoIdentidad  $tipo
     * @param  Closure(Set, array<string, ?string>): void  $llenar  receives what the service found
     */
    public static function accion(string $campo, Closure $tipo, Closure $llenar): Action
    {
        return Action::make('consultarDocumento')
            ->label('Buscar datos')
            ->icon(Heroicon::OutlinedMagnifyingGlass)
            ->visible(fn (Get $get) => ConsultaDocumento::disponible($tipo($get)))
            ->action(function (Get $get, Set $set) use ($campo, $tipo, $llenar) {
                try {
                    $datos = app(ConsultaDocumento::class)->consultar($tipo($get), (string) $get($campo));
                } catch (RuntimeException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }

                $llenar($set, $datos);

                if ($datos['aviso']) {
                    Notification::make()->warning()->title($datos['aviso'])->persistent()->send();
                }
            });
    }
}
