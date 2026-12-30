<?php

namespace App\Filament\Resources\Compras\Pages;

use App\Enums\EstadoCompra;
use App\Enums\FormaPagoCompra;
use App\Enums\MedioPago;
use App\Enums\Permiso;
use App\Filament\Resources\Compras\CompraResource;
use App\Models\Compra;
use App\Models\PagoCompra;
use App\Services\Compras\CompraService;
use App\Support\Permisos;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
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
            Action::make('pagar')
                ->label('Registrar pago')
                ->color('success')
                ->visible(fn (Compra $record) => Permisos::puede(Permiso::GestionarCompras) && $record->saldo > 0)
                ->modalDescription(fn (Compra $record) => 'Falta pagar S/ '.$record->saldo.' a '.$record->proveedor->razon_social.'.')
                ->fillForm(fn (Compra $record) => ['fecha' => today()->toDateString(), 'medio' => MedioPago::Transferencia->value, 'monto' => $record->saldo])
                ->schema([
                    DatePicker::make('fecha')->label('Fecha del pago')->required()->maxDate(today()),
                    Select::make('medio')->label('Pagado con')->options(MedioPago::class)->required()->selectablePlaceholder(false),
                    TextInput::make('monto')->label('Monto (S/)')->numeric()->minValue(0.01)->required(),
                    TextInput::make('referencia')->label('N.° de operación')->maxLength(255),
                ])
                ->action(fn (Compra $record, array $data, Action $action) => $this->ejecutar(
                    $action,
                    fn () => app(CompraService::class)->registrarPago($record, $data),
                    'Pago registrado',
                )),
            Action::make('anularPago')
                ->label('Anular pago')
                ->color('danger')
                ->visible(fn (Compra $record) => Permisos::puede(Permiso::GestionarCompras)
                    && $record->forma_pago === FormaPagoCompra::Credito && $record->pagos()->whereNull('anulado_at')->exists())
                ->modalDescription('El importe vuelve a figurar como deuda con el proveedor. Úsalo si el pago se registró por error.')
                ->schema([
                    Select::make('pago_id')->label('Pago')->required()
                        ->options(fn (Compra $record) => $record->pagos()->whereNull('anulado_at')->get()
                            ->mapWithKeys(fn (PagoCompra $p) => [$p->id => "{$p->fecha->format('d/m/Y')} · {$p->medio->getLabel()} · {$p->monto}"])),
                ])
                ->action(fn (Compra $record, array $data, Action $action) => $this->ejecutar(
                    $action,
                    fn () => app(CompraService::class)->anularPago($record->pagos()->findOrFail($data['pago_id'])),
                    'Pago anulado',
                )),
            Action::make('anular')
                ->label('Anular compra')
                ->color('danger')
                ->visible(fn (Compra $record) => Permisos::puede(Permiso::GestionarCompras) && $record->estado !== EstadoCompra::Anulada
                    && ! ($record->forma_pago === FormaPagoCompra::Credito && $record->pagado > 0))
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
