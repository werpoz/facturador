<?php

namespace App\Filament\Resources\Ventas\Pages;

use App\Enums\EstadoComprobante;
use App\Enums\EstadoVenta;
use App\Enums\MedioPago;
use App\Enums\Permiso;
use App\Filament\Resources\Comprobantes\ComprobanteResource;
use App\Filament\Resources\Ventas\VentaResource;
use App\Models\Pago;
use App\Models\Venta;
use App\Services\Ventas\CobroService;
use App\Support\Permisos;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;

class ViewVenta extends ViewRecord
{
    protected static string $resource = VentaResource::class;

    public function getTitle(): string
    {
        return "Venta {$this->record->codigo}";
    }

    /**
     * Anular, devolver o descontar sobre un comprobante ya aceptado se hace con una nota de crédito.
     * Se muestra con su nombre SUNAT ("anular" a secas se confunde con la comunicación de baja):
     * el formulario copia el comprobante y el usuario elige el motivo.
     */
    protected function getHeaderActions(): array
    {
        $puedeNotas = Permisos::puede(Permiso::EmitirNotas);
        $vigente = fn (Venta $record) => $puedeNotas && $record->estado->estaVigente() && $record->principal;

        return [
            Action::make('registrarPago')
                ->label('Registrar pago')
                ->icon(Heroicon::OutlinedBanknotes)
                ->color('success')
                ->visible(fn (Venta $record) => Permisos::puede(Permiso::EmitirVentas) && $record->saldo()->isPositive())
                ->modalDescription(fn (Venta $record) => "Saldo pendiente: {$record->moneda->value} {$record->saldo()}")
                ->fillForm(fn (Venta $record) => [
                    'fecha' => today()->toDateString(), 'medio' => MedioPago::Efectivo->value, // The next instalment still owed; a credit sale without a schedule proposes the whole balance
                    'monto' => $record->cuotas()->first(fn (array $c) => (float) $c['saldo'] > 0)['saldo'] ?? (string) $record->saldo(),
                ])
                ->schema([
                    DatePicker::make('fecha')->label('Fecha del pago')->required()->maxDate(today()),
                    Select::make('medio')->label('Medio de pago')->options(MedioPago::class)->required()->selectablePlaceholder(false),
                    TextInput::make('monto')->numeric()->minValue(0.01)->required(),
                    TextInput::make('referencia')->label('N.° de operación')->maxLength(255),
                ])
                ->action(fn (Venta $record, array $data, Action $action) => $this->ejecutar(
                    $action, fn () => app(CobroService::class)->registrar($record, $data), 'Pago registrado',
                )),
            Action::make('anularPago')
                ->label('Anular pago')
                ->color('danger')
                ->visible(fn (Venta $record) => Permisos::puede(Permiso::EmitirNotas)
                    && $record->cobrosVigentes()->isNotEmpty())
                ->modalDescription('El importe vuelve al saldo pendiente. Úsalo si el pago se registró por error.')
                ->schema([
                    Select::make('pago_id')->label('Pago')->required()
                        ->options(fn (Venta $record) => $record->cobrosVigentes()->mapWithKeys(fn (Pago $p) => [
                            $p->id => "{$p->fechaPago()->format('d/m/Y')} · {$p->medio->getLabel()} · {$p->monto}",
                        ])),
                ])
                ->action(fn (Venta $record, array $data, Action $action) => $this->ejecutar(
                    $action, fn () => app(CobroService::class)->anular($record->pagos()->findOrFail($data['pago_id'])), 'Pago anulado',
                )),
            Action::make('nota_credito')
                ->label('Nota de crédito')
                ->tooltip('Anular, devolver productos o aplicar un descuento sobre este comprobante')
                ->icon(Heroicon::OutlinedReceiptRefund)
                ->color('gray')
                ->visible($vigente)
                ->url(fn (Venta $record) => ComprobanteResource::getUrl('create', [
                    'referencia' => $record->comprobante_principal_id,
                ])),
            Action::make('corregir')
                ->label('Corregir comprobante rechazado')
                ->icon(Heroicon::OutlinedWrench)
                ->color('warning')
                ->visible(fn (Venta $record) => $record->estado === EstadoVenta::Rechazada && $record->principal)
                ->url(fn (Venta $record) => ComprobanteResource::getUrl('view', ['record' => $record->comprobante_principal_id])),
            Action::make('continuar')
                ->label('Continuar borrador')
                ->icon(Heroicon::OutlinedPencilSquare)
                ->visible(fn (Venta $record) => $record->principal?->estado === EstadoComprobante::Borrador)
                ->url(fn (Venta $record) => ComprobanteResource::getUrl('edit', ['record' => $record->comprobante_principal_id])),
            Action::make('imprimir')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->visible(fn (Venta $record) => $record->principal?->correlativo !== null)
                ->url(fn (Venta $record) => route('comprobantes.imprimir', $record->comprobante_principal_id))
                ->openUrlInNewTab(),
        ];
    }

    private function ejecutar(Action $action, Closure $operacion, string $mensaje): void
    {
        try {
            $operacion();
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();
            $action->halt();
        }

        $this->record->refresh()->unsetRelations();
        Notification::make()->success()->title($mensaje)->send();
    }
}
