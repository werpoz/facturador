<?php

namespace App\Filament\Resources\Ventas;

use App\Enums\EstadoVenta;
use App\Enums\Permiso;
use App\Filament\Concerns\AutorizaBorrado;
use App\Filament\Concerns\EtiquetasEnEspanol;
use App\Filament\Resources\Comprobantes\ComprobanteResource;
use App\Filament\Resources\Pedidos\PedidoResource;
use App\Filament\Resources\Ventas\Pages\ListVentas;
use App\Filament\Resources\Ventas\Pages\ViewVenta;
use App\Models\Comprobante;
use App\Models\Pago;
use App\Models\Venta;
use App\Support\Permisos;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Vista COMERCIAL: una fila por venta, con su saldo real después de devoluciones.
 * Las ventas no se crean ni editan aquí: nacen al crear una factura/boleta
 * y su estado se calcula a partir de sus comprobantes.
 */
class VentaResource extends Resource
{
    use AutorizaBorrado;
    use EtiquetasEnEspanol;

    protected static ?string $model = Venta::class;

    protected static string|BackedEnum|null $navigationIcon = null;

    protected static string|UnitEnum|null $navigationGroup = 'Ventas';

    protected static ?string $navigationLabel = 'Notas de venta';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'nota de venta';

    protected static ?string $pluralModelLabel = 'notas de venta';

    public static function canViewAny(): bool
    {
        return Permisos::puede(Permiso::VerVentas);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['cliente', 'principal.cuotas', 'principal.pedido', 'principal.pedidoDelAnticipo', 'pagos']))
            ->columns([
                TextColumn::make('fecha')->date('d/m/Y')->sortable()->visibleFrom('md'),
                TextColumn::make('resumen')
                    ->label('Nota de venta')
                    ->hiddenFrom('md')
                    ->getStateUsing(fn (Venta $record) => $record->codigo)
                    ->weight('bold')
                    ->description(fn (Venta $record) => str($record->cliente->razon_social)->limit(18).' · '.$record->fecha->format('d/m')),
                TextColumn::make('codigo')->label('Nota de venta')->weight('bold')->visibleFrom('md')
                    ->searchable(query: fn (Builder $query, string $search) => $query
                        ->where('numero', (int) preg_replace('/\D/', '', $search))),
                TextColumn::make('cliente.razon_social')->label('Cliente')
                    ->description(fn (Venta $record) => $record->cliente->numero_documento)
                    ->searchable(['razon_social', 'numero_documento'])->wrap()->visibleFrom('md'),
                TextColumn::make('principal.numero')->label('Comprobante')
                    ->description(fn (Venta $record) => collect([$record->principal?->tipo_comprobante->getLabel(), $record->origen()])
                        ->filter()->join(' · '))->visibleFrom('lg'),
                TextColumn::make('total')->money(fn (Venta $record) => $record->moneda->value, locale: 'es_PE')->alignEnd()->visibleFrom('lg'),
                TextColumn::make('acreditado')->label('Devuelto')
                    ->money(fn (Venta $record) => $record->moneda->value, locale: 'es_PE')->alignEnd()
                    ->color('danger')
                    ->placeholder('-')
                    ->visibleFrom('lg')
                    ->getStateUsing(fn (Venta $record) => $record->acreditado > 0 ? $record->acreditado : null),
                TextColumn::make('neto')->label('Neto')->weight('bold')
                    ->money(fn (Venta $record) => $record->moneda->value, locale: 'es_PE')->alignEnd()->sortable(),
                TextColumn::make('saldo')->label('Saldo')->alignEnd()->placeholder('-')
                    ->getStateUsing(fn (Venta $record) => $record->saldo()->isPositive() ? (string) $record->saldo() : null)
                    ->money(fn (Venta $record) => $record->moneda->value, locale: 'es_PE')
                    ->color(fn (Venta $record) => $record->tieneCuotasVencidas() ? 'danger' : 'warning')
                    ->description(fn (Venta $record) => $record->tieneCuotasVencidas() ? 'Vencida' : null),
                TextColumn::make('estado')->badge(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('estado')->options(EstadoVenta::class)->multiple(),
                Filter::make('por_cobrar')->label('Por cobrar')->toggle()
                    ->query(fn (Builder $query) => $query->porCobrar()),
                Filter::make('fecha')
                    ->schema([DatePicker::make('desde'), DatePicker::make('hasta')])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['desde'] ?? null, fn ($q, $d) => $q->whereDate('fecha', '>=', $d))
                        ->when($data['hasta'] ?? null, fn ($q, $d) => $q->whereDate('fecha', '<=', $d))),
            ])
            ->recordActions([ViewAction::make()]);
    }

    public static function infolist(Schema $schema): Schema
    {
        $money = fn (Venta $record) => $record->moneda->value;

        return $schema->columns(3)->components([
            Section::make('Nota de venta')
                ->columnSpan(2)
                ->columns(3)
                ->schema([
                    TextEntry::make('codigo')->label('Número interno')->weight('bold'),
                    TextEntry::make('fecha')->date('d/m/Y'),
                    TextEntry::make('estado')->badge(),
                    TextEntry::make('cliente.razon_social')->label('Cliente')->columnSpan(2),
                    TextEntry::make('cliente.numero_documento')->label('Documento'),
                    TextEntry::make('origen')->label('Tipo de venta')->badge()->color('info')
                        ->state(fn (Venta $record) => $record->origen())
                        ->visible(fn (Venta $record) => $record->pedidoRelacionado() !== null)
                        ->url(fn (Venta $record) => PedidoResource::canViewAny()
                            ? PedidoResource::getUrl('view', ['record' => $record->pedidoRelacionado()]) : null),
                ]),

            Section::make('Montos')
                ->columnSpan(1)
                ->extraAttributes(['class' => 'qf-totales'])
                ->schema([
                    TextEntry::make('total')->label('Vendido')->money($money, locale: 'es_PE')->inlineLabel(),
                    TextEntry::make('acreditado')->label('Devuelto')->money($money, locale: 'es_PE')->inlineLabel()
                        ->color('danger')->visible(fn (Venta $record) => $record->acreditado > 0),
                    TextEntry::make('debitado')->label('Cargos')->money($money, locale: 'es_PE')->inlineLabel()
                        ->visible(fn (Venta $record) => $record->debitado > 0),
                    TextEntry::make('neto')->label('NETO')->money($money, locale: 'es_PE')->inlineLabel()
                        ->size('lg')->weight('bold')->color('primary'),
                    TextEntry::make('detraccion')->label('Detracción')->inlineLabel()
                        ->state(fn (Venta $record) => (string) $record->principal?->detraccion_retenido)->money($money, locale: 'es_PE')
                        ->visible(fn (Venta $record) => (bool) $record->principal?->sujeto_detraccion),
                    TextEntry::make('pagado')->label('Pagado')->inlineLabel()
                        ->state(fn (Venta $record) => (string) $record->pagado())->money($money, locale: 'es_PE')
                        ->visible(fn (Venta $record) => $record->porCobrar()),
                    TextEntry::make('saldo')->label('SALDO')->inlineLabel()->weight('bold')->color('warning')
                        ->state(fn (Venta $record) => (string) $record->saldo())->money($money, locale: 'es_PE')
                        ->visible(fn (Venta $record) => $record->porCobrar()),
                ]),

            Section::make('Cuotas')
                ->columnSpanFull()
                ->visible(fn (Venta $record) => $record->cuotas()->isNotEmpty())
                ->schema([
                    RepeatableEntry::make('cronograma')
                        ->hiddenLabel()
                        ->state(fn (Venta $record) => $record->cuotas()->map(fn (array $c) => [
                            'numero' => $c['numero'],
                            'fecha' => $c['fecha']->format('d/m/Y'),
                            'monto' => "{$record->moneda->value} {$c['monto']}",
                            'saldo' => "{$record->moneda->value} {$c['saldo']}",
                            'situacion' => match (true) {
                                (float) $c['saldo'] === 0.0 => 'Pagada',
                                $c['vencida'] => 'Vencida',
                                default => 'Pendiente',
                            },
                        ])->all())
                        ->table([
                            TableColumn::make('Cuota'),
                            TableColumn::make('Vence'),
                            TableColumn::make('Monto'),
                            TableColumn::make('Falta'),
                            TableColumn::make('Estado'),
                        ])
                        ->schema([
                            TextEntry::make('numero'),
                            TextEntry::make('fecha'),
                            TextEntry::make('monto'),
                            TextEntry::make('saldo'),
                            TextEntry::make('situacion')->badge()->color(fn (string $state) => match ($state) {
                                'Pagada' => 'success',
                                'Vencida' => 'danger',
                                default => 'warning',
                            }),
                        ]),
                ]),

            Section::make('Pagos')
                ->columnSpanFull()
                ->visible(fn (Venta $record) => $record->pagos->isNotEmpty())
                ->schema([
                    RepeatableEntry::make('lista_pagos')
                        ->hiddenLabel()
                        ->state(fn (Venta $record) => $record->pagos->map(fn (Pago $p) => [
                            'fecha' => $p->fechaPago()->format('d/m/Y'),
                            'medio' => $p->medio->getLabel(),
                            'monto' => "{$record->moneda->value} {$p->monto}",
                            'referencia' => $p->referencia,
                            'vuelto' => $p->vuelto > 0 ? "{$record->moneda->value} {$p->vuelto}" : null,
                            'situacion' => $p->anulado_at ? 'Anulado' : 'Vigente',
                        ])->all())
                        ->table([
                            TableColumn::make('Fecha'),
                            TableColumn::make('Medio'),
                            TableColumn::make('Monto'),
                            TableColumn::make('N.° de operación'),
                            TableColumn::make('Vuelto'),
                            TableColumn::make('Situación'),
                        ])
                        ->schema([
                            TextEntry::make('fecha'),
                            TextEntry::make('medio'),
                            TextEntry::make('monto'),
                            TextEntry::make('referencia')->placeholder('-'),
                            TextEntry::make('vuelto')->placeholder('-'),
                            TextEntry::make('situacion')->badge()
                                ->color(fn (string $state) => $state === 'Anulado' ? 'danger' : 'success'),
                        ]),
                ]),

            Section::make('Ventas del mismo pedido')
                ->description('Los anticipos y el comprobante final del pedido. Cada uno es una venta.')
                ->columnSpanFull()
                ->visible(fn (Venta $record) => $record->pedidoRelacionado() !== null)
                ->schema([
                    RepeatableEntry::make('del_pedido')
                        ->hiddenLabel()
                        ->state(fn (Venta $record) => PedidoResource::comprobantes($record->pedidoRelacionado()))
                        ->table([
                            TableColumn::make('Concepto'),
                            TableColumn::make('Comprobante'),
                            TableColumn::make('Venta'),
                            TableColumn::make('Total'),
                            TableColumn::make('Estado SUNAT'),
                        ])
                        ->schema([
                            TextEntry::make('concepto')
                                ->state(fn (Comprobante $record) => $record->es_anticipo ? 'Anticipo' : 'Comprobante final'),
                            TextEntry::make('numero')->color('primary')
                                ->url(fn (Comprobante $record) => PedidoResource::enlace($record)),
                            TextEntry::make('venta.codigo')->weight('bold')->color('primary')
                                ->url(fn (Comprobante $record) => $record->venta_id
                                    ? self::getUrl('view', ['record' => $record->venta_id]) : null),
                            TextEntry::make('total')->money(fn (Comprobante $record) => $record->moneda->value, locale: 'es_PE'),
                            TextEntry::make('estado')->badge(),
                        ]),
                ]),

            Section::make('Comprobantes de esta venta')
                ->description('El comprobante original y todas sus notas de crédito o débito, en orden.')
                ->columnSpanFull()
                ->schema([
                    RepeatableEntry::make('comprobantes')
                        ->hiddenLabel()
                        ->table([
                            TableColumn::make('Fecha'),
                            TableColumn::make('Tipo'),
                            TableColumn::make('Número'),
                            TableColumn::make('Motivo'),
                            TableColumn::make('Total'),
                            TableColumn::make('Estado SUNAT'),
                        ])
                        ->schema([
                            TextEntry::make('fecha_emision')->date('d/m/Y'),
                            TextEntry::make('tipo_comprobante'),
                            TextEntry::make('numero')->weight('bold')->color('primary')
                                ->url(fn (Comprobante $record) => ComprobanteResource::getUrl('view', ['record' => $record])),
                            TextEntry::make('motivo_descripcion')->placeholder('-'),
                            TextEntry::make('total')->money(fn (Comprobante $record) => $record->moneda->value, locale: 'es_PE'),
                            TextEntry::make('estado')->badge(),
                        ]),
                ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListVentas::route('/'),
            'view' => ViewVenta::route('/{record}'),
        ];
    }
}
