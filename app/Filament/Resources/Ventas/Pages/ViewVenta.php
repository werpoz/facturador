<?php

namespace App\Filament\Resources\Ventas\Pages;

use App\Enums\EstadoComprobante;
use App\Enums\EstadoVenta;
use App\Enums\Permiso;
use App\Filament\Resources\Comprobantes\ComprobanteResource;
use App\Filament\Resources\Ventas\VentaResource;
use App\Models\Venta;
use App\Support\Permisos;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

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
}
