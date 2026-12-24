<?php

namespace App\Filament\Concerns;

use App\Services\Importacion\Importador;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/** "Import from Excel" and "Download template" header actions of a list page. */
trait AccionesImportar
{
    /** @param class-string<Importador> $clase */
    protected function accionesImportar(string $clase): array
    {
        $puede = fn () => static::getResource()::canCreate();

        return [
            Action::make('plantilla')
                ->label('Plantilla')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->visible($puede)
                ->action(function () use ($clase) {
                    $plantilla = app($clase)->plantilla();
                    $ruta = tempnam(sys_get_temp_dir(), 'plantilla');
                    $excel = new Writer;
                    $excel->openToFile($ruta);
                    $excel->addRow(Row::fromValues($plantilla['cabecera']));
                    $excel->addRow(Row::fromValues($plantilla['ejemplo']));
                    $excel->close();

                    return response()->download($ruta, 'plantilla-'.static::getResource()::getSlug().'.xlsx')->deleteFileAfterSend();
                }),
            Action::make('importar')
                ->label('Importar desde Excel')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('gray')
                ->visible($puede)
                ->modalDescription('Archivo .xlsx o .csv con las columnas de la plantilla. Lo que ya existe no se cambia; si una fila tiene un error, no se importa nada.')
                ->schema([
                    FileUpload::make('archivo')->label('Archivo')->required()->storeFiles(false)->maxSize(2048)
                        ->rule('extensions:xlsx,csv'),
                ])
                ->modalSubmitActionLabel('Importar')
                ->action(function (array $data) use ($clase) {
                    /** @var TemporaryUploadedFile $archivo */
                    $archivo = $data['archivo'];

                    try {
                        $r = app($clase)->importar(Filament::getTenant(), $archivo->getRealPath(), $archivo->getClientOriginalExtension());
                    } catch (ValidationException $e) {
                        Notification::make()->danger()->title('No se importó nada')
                            ->body(implode('<br>', array_map('e', collect($e->errors())->flatten()->all())))
                            ->persistent()->send();

                        return;
                    }

                    Notification::make()->success()->title("Se importaron {$r['creados']}")
                        ->body($r['omitidos'] ? "{$r['omitidos']} ya existían y no se cambiaron." : null)->send();
                }),
        ];
    }
}
