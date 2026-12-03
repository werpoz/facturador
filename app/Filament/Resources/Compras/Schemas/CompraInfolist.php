<?php

namespace App\Filament\Resources\Compras\Schemas;

use App\Enums\FormaPagoCompra;
use App\Models\Compra;
use App\Models\PagoCompra;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class CompraInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            Section::make('Documento')
                ->columnSpan(2)
                ->columns(3)
                ->schema([
                    TextEntry::make('tipo_documento')->label('Tipo'),
                    TextEntry::make('documento')->label('Serie y número')->weight('bold'),
                    TextEntry::make('estado')->badge(),
                    TextEntry::make('proveedor.razon_social')->label('Proveedor')->columnSpan(2),
                    TextEntry::make('proveedor.numero_documento')->label('Documento del proveedor'),
                    TextEntry::make('fecha_emision')->label('Fecha')->date('d/m/Y'),
                    TextEntry::make('forma_pago')->label('Forma de pago'),
                    TextEntry::make('fecha_vencimiento')->label('Vence')->date('d/m/Y')
                        ->visible(fn (Compra $record) => $record->forma_pago === FormaPagoCompra::Credito)
                        ->color(fn (Compra $record) => $record->estaVencida() ? 'danger' : null)
                        ->helperText(fn (Compra $record) => $record->estaVencida() ? 'Vencida' : null),
                    TextEntry::make('observaciones')->columnSpanFull()->placeholder('-'),
                    TextEntry::make('motivo_anulacion')->label('Motivo de anulación')->columnSpanFull()->color('danger')
                        ->visible(fn (Compra $record) => $record->anulada_at !== null),
                ]),

            Section::make('Montos')
                ->columnSpan(1)
                ->extraAttributes(['class' => 'qf-totales'])
                ->schema([
                    TextEntry::make('op_gravadas')->label('Gravadas')->money('PEN', locale: 'es_PE')->inlineLabel(),
                    TextEntry::make('op_exoneradas')->label('Exoneradas')->money('PEN', locale: 'es_PE')->inlineLabel()
                        ->visible(fn (Compra $record) => $record->op_exoneradas > 0),
                    TextEntry::make('op_inafectas')->label('Inafectas')->money('PEN', locale: 'es_PE')->inlineLabel()
                        ->visible(fn (Compra $record) => $record->op_inafectas > 0),
                    TextEntry::make('igv')->label('IGV')->money('PEN', locale: 'es_PE')->inlineLabel(),
                    TextEntry::make('total')->label('TOTAL')->money('PEN', locale: 'es_PE')->inlineLabel()
                        ->size('lg')->weight('bold')->color('primary'),
                    TextEntry::make('pagado')->label('Pagado')->money('PEN', locale: 'es_PE')->inlineLabel()->color('success'),
                    TextEntry::make('saldo')->label('Por pagar')->money('PEN', locale: 'es_PE')->inlineLabel()
                        ->weight('bold')->color(fn (Compra $record) => $record->saldo > 0 ? 'warning' : 'gray'),
                ]),

            Section::make('Pagos al proveedor')
                ->columnSpanFull()
                ->visible(fn (Compra $record) => $record->pagos->isNotEmpty())
                ->schema([
                    RepeatableEntry::make('pagos')
                        ->hiddenLabel()
                        ->table([
                            TableColumn::make('Fecha'),
                            TableColumn::make('Medio'),
                            TableColumn::make('N.° de operación'),
                            TableColumn::make('Monto'),
                            TableColumn::make('Registrado por'),
                        ])
                        ->schema([
                            TextEntry::make('fecha')->date('d/m/Y'),
                            TextEntry::make('medio'),
                            TextEntry::make('referencia')->placeholder('-'),
                            TextEntry::make('monto')->money('PEN', locale: 'es_PE')
                                ->color(fn (PagoCompra $record) => $record->anulado_at ? 'gray' : null)
                                ->helperText(fn (PagoCompra $record) => $record->anulado_at ? 'Anulado con la compra' : null),
                            TextEntry::make('user.name')->placeholder('Sistema'),
                        ]),
                ]),

            Section::make('Productos')
                ->columnSpanFull()
                ->schema([
                    RepeatableEntry::make('items')
                        ->hiddenLabel()
                        ->table([
                            TableColumn::make('Producto'),
                            TableColumn::make('Cantidad'),
                            TableColumn::make('Costo unit. (inc. IGV)'),
                            TableColumn::make('IGV'),
                            TableColumn::make('Total'),
                        ])
                        ->schema([
                            TextEntry::make('descripcion'),
                            TextEntry::make('cantidad')->numeric(decimalPlaces: 2),
                            TextEntry::make('costo_unitario')->money('PEN', locale: 'es_PE'),
                            TextEntry::make('igv')->money('PEN', locale: 'es_PE'),
                            TextEntry::make('total')->money('PEN', locale: 'es_PE'),
                        ]),
                ]),
        ]);
    }
}
