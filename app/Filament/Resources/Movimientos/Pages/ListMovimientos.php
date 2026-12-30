<?php

namespace App\Filament\Resources\Movimientos\Pages;

use App\Enums\Permiso;
use App\Enums\TipoMovimientoStock;
use App\Filament\Resources\Movimientos\MovimientoResource;
use App\Filament\Resources\Productos\ProductoResource;
use App\Models\Producto;
use App\Services\Inventario\StockService;
use App\Support\Permisos;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class ListMovimientos extends ListRecords
{
    protected static string $resource = MovimientoResource::class;

    public function getTitle(): string
    {
        return 'Movimientos: entradas y salidas';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('salida')
                ->label('Registrar salida')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->visible(fn () => Permisos::puede(Permiso::GestionarProductos))
                ->modalDescription('Para mercadería que sale del almacén sin emitir factura ni boleta.')
                ->modalSubmitActionLabel('Guardar')
                ->schema([
                    Select::make('producto_id')
                        ->label('Producto')
                        ->options(fn () => self::productos()->orderBy('descripcion')->pluck('descripcion', 'id'))
                        ->searchable()
                        ->required(),
                    TextInput::make('cantidad')->label('Cantidad que sale')->numeric()->minValue(0.0001)->required(),
                    TextInput::make('motivo')->label('Motivo')->required()->maxLength(200),
                ])
                ->action(function (array $data) {
                    $movement = ProductoResource::registrarMovimiento(
                        self::productos()->findOrFail($data['producto_id']),
                        TipoMovimientoStock::Salida,
                        $data['cantidad'],
                        $data['motivo'],
                    );
                    Notification::make()->success()
                        ->title('Salida registrada: quedan '.StockService::fmt($movement->stock_resultante))
                        ->send();
                }),
        ];
    }

    private static function productos(): Builder
    {
        return Producto::query()
            ->where('empresa_id', Filament::getTenant()->id)
            ->where('activo', true)
            ->where('controla_stock', true);
    }
}
