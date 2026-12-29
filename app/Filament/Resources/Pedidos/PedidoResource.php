<?php

namespace App\Filament\Resources\Pedidos;

use App\Enums\EstadoComprobante;
use App\Enums\EstadoPedido;
use App\Enums\Permiso;
use App\Enums\TipoComprobante;
use App\Filament\Concerns\EtiquetasEnEspanol;
use App\Filament\Resources\Comprobantes\ComprobanteResource;
use App\Filament\Resources\Comprobantes\Schemas\ComprobanteForm;
use App\Filament\Resources\Cotizaciones\CotizacionResource;
use App\Filament\Resources\Cotizaciones\Schemas\CotizacionForm;
use App\Filament\Resources\Pedidos\Pages\CreatePedido;
use App\Filament\Resources\Pedidos\Pages\ListPedidos;
use App\Filament\Resources\Pedidos\Pages\ViewPedido;
use App\Models\Comprobante;
use App\Models\Pedido;
use App\Services\Pedidos\PedidoService;
use App\Services\Ventas\AnticipoService;
use App\Support\Permisos;
use BackedEnum;
use Brick\Math\BigDecimal;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class PedidoResource extends Resource
{
    use EtiquetasEnEspanol;

    protected static ?string $model = Pedido::class;

    protected static ?string $slug = 'pedidos';

    protected static string|BackedEnum|null $navigationIcon = null;

    protected static string|UnitEnum|null $navigationGroup = 'Preventa';

    protected static ?string $navigationLabel = 'Pedidos';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'pedido';

    protected static ?string $pluralModelLabel = 'pedidos';

    public static function canViewAny(): bool
    {
        return Permisos::puede(Permiso::VerVentas);
    }

    public static function canCreate(): bool
    {
        return Permisos::puede(Permiso::EmitirVentas);
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return CotizacionForm::configure($schema, pedido: true);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make()->columns(3)->schema([
                TextEntry::make('cliente.razon_social')->label('Cliente')->columnSpan(2),
                TextEntry::make('situacion')->label('Estado')->badge()->state(fn (Pedido $record) => $record->situacion()),
                TextEntry::make('fecha')->date('d/m/Y'),
                TextEntry::make('reserva')->label('Stock')
                    ->state(fn (Pedido $record) => $record->reserva_stock ? 'Reservado hasta facturar o anular' : 'Sin reserva'),
                TextEntry::make('total')->formatStateUsing(fn ($state, Pedido $record) => $record->moneda->simbolo().' '.number_format((float) $state, 2))->weight('bold'),
                TextEntry::make('cotizacion.codigo')->label('Cotización')->placeholder('—')
                    ->url(fn (Pedido $record) => $record->cotizacion ? CotizacionResource::getUrl('view', ['record' => $record->cotizacion]) : null),
                TextEntry::make('comprobante')->label('Facturado en')->placeholder('—')->color('primary')
                    ->state(fn (Pedido $record) => $record->convertidaEn())
                    ->url(fn (Pedido $record) => $record->comprobante ? ComprobanteResource::getUrl('view', ['record' => $record->comprobante]) : null),
                TextEntry::make('observaciones')->label('Condiciones')->placeholder('—')->columnSpanFull(),
            ]),
            Section::make('Comprobantes')
                ->visible(fn (Pedido $record) => self::comprobantes($record)->isNotEmpty())
                ->columns(3)
                ->schema([
                    TextEntry::make('adelantado')->label('Adelantado')
                        ->visible(fn (Pedido $record) => $record->anticipos()->exists())
                        ->state(fn (Pedido $record) => self::importe($record, app(AnticipoService::class)->adelantado($record))),
                    // Once invoiced, what is owed lives on the final document
                    TextEntry::make('falta')->label('Falta cobrar')->weight('bold')->color('warning')
                        ->visible(fn (Pedido $record) => $record->anticipos()->exists() && $record->situacion() === EstadoPedido::Pendiente)
                        ->state(fn (Pedido $record) => self::importe($record, BigDecimal::of($record->total)->minus(app(AnticipoService::class)->adelantado($record)))),
                    TextEntry::make('borrador')->label('En borrador (sin emitir)')
                        ->visible(fn (Pedido $record) => app(AnticipoService::class)->enBorrador($record)->isPositive())
                        ->state(fn (Pedido $record) => self::importe($record, app(AnticipoService::class)->enBorrador($record))),
                    RepeatableEntry::make('documentos')
                        ->state(fn (Pedido $record) => self::comprobantes($record))
                        ->hiddenLabel()
                        ->columnSpanFull()
                        ->table([
                            TableColumn::make('Fecha'),
                            TableColumn::make('Concepto'),
                            TableColumn::make('Comprobante'),
                            TableColumn::make('Monto'),
                            TableColumn::make('Estado'),
                            TableColumn::make('Imprimir'),
                        ])
                        ->schema([
                            TextEntry::make('fecha_emision')->date('d/m/Y'),
                            TextEntry::make('concepto')->state(fn (Comprobante $record) => $record->es_anticipo ? 'Anticipo' : 'Comprobante final'),
                            TextEntry::make('numero')->weight('bold')->color('primary')
                                ->url(fn (Comprobante $record) => self::enlace($record)),
                            TextEntry::make('total')->money(fn (Comprobante $record) => $record->moneda->value, locale: 'es_PE'),
                            TextEntry::make('estado')->badge(),
                            TextEntry::make('imprimir')->state('Imprimir')->color('primary')
                                ->url(fn (Comprobante $record) => route('comprobantes.imprimir', $record), shouldOpenInNewTab: true),
                        ]),
                ]),
            Section::make('Detalle')->schema([
                RepeatableEntry::make('items')->hiddenLabel()->columns(4)->schema([
                    TextEntry::make('descripcion')->label('Descripción'),
                    TextEntry::make('cantidad')->formatStateUsing(fn ($state) => (string) (float) $state),
                    TextEntry::make('precio_unitario')->label('P. unit. (inc. IGV)')->numeric(2),
                    TextEntry::make('total')->numeric(2),
                ]),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('comprobante'))
            ->columns([
                TextColumn::make('fecha')->date('d/m/Y')->sortable(),
                TextColumn::make('numero')->label('Número')->weight('bold')->searchable()
                    ->formatStateUsing(fn (Pedido $record) => $record->codigo),
                TextColumn::make('cliente.razon_social')->label('Cliente')->wrap()->searchable(),
                TextColumn::make('total')->alignEnd()
                    ->formatStateUsing(fn ($state, Pedido $record) => $record->moneda->simbolo().' '.number_format((float) $state, 2)),
                TextColumn::make('situacion')->label('Estado')->badge()->state(fn (Pedido $record) => $record->situacion()),
                IconColumn::make('reserva_stock')->label('Reserva')->boolean()->visibleFrom('md'),
                TextColumn::make('facturado_en')->label('Facturado en')->placeholder('—')->color('primary')
                    ->state(fn (Pedido $record) => $record->convertidaEn())
                    ->url(fn (Pedido $record) => $record->comprobante ? ComprobanteResource::getUrl('view', ['record' => $record->comprobante]) : null),
            ])
            ->defaultSort('id', 'desc')
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    ...self::acciones(),
                ]),
            ]);
    }

    /** Shared by the list and the detail page. */
    public static function acciones(): array
    {
        return [
            // A document left as a draft: one click back to it
            Action::make('continuar')
                ->label('Continuar borrador')
                ->icon(Heroicon::OutlinedPencilSquare)
                ->color('warning')
                ->visible(fn (Pedido $record) => self::canCreate() && self::borradorPendiente($record) !== null)
                ->url(fn (Pedido $record) => ($c = self::borradorPendiente($record)) ? self::enlace($c) : null),
            Action::make('convertir')
                ->label('Convertir a comprobante')
                ->icon(Heroicon::OutlinedDocumentCheck)
                ->color('success')
                ->visible(fn (Pedido $record) => $record->convertible() && self::canCreate())
                ->modalDescription('Se creará un borrador con los precios del pedido para que lo revises antes de emitir.')
                ->modalSubmitActionLabel('Crear borrador')
                ->schema(self::camposDeComprobante())
                ->action(function (Pedido $record, array $data, Action $action) {
                    try {
                        $borrador = app(PedidoService::class)->convertir($record, self::tipo($data['tipo_comprobante']), (int) $data['serie_id']);
                    } catch (ValidationException $e) {
                        Notification::make()->danger()->title('No se pudo convertir')->body(collect($e->errors())->flatten()->implode(' '))->send();
                        $action->halt();
                    }
                    $action->redirect(ComprobanteResource::getUrl('edit', ['record' => $borrador]));
                }),
            Action::make('anticipo')
                ->label('Registrar anticipo')
                ->icon(Heroicon::OutlinedBanknotes)
                ->color('gray')
                ->visible(fn (Pedido $record) => $record->convertible() && self::canCreate())
                ->modalDescription('Se creará el borrador del comprobante por el adelanto. El pedido sigue pendiente hasta la factura final.')
                ->modalSubmitActionLabel('Crear borrador')
                ->schema([
                    ...self::camposDeComprobante(),
                    TextInput::make('monto')->label('Monto cobrado (con IGV)')->numeric()->minValue(0.01)->required(),
                ])
                ->action(function (Pedido $record, array $data, Action $action) {
                    try {
                        $borrador = app(AnticipoService::class)->crear($record, self::tipo($data['tipo_comprobante']), (int) $data['serie_id'], $data['monto']);
                    } catch (ValidationException $e) {
                        Notification::make()->danger()->title('No se pudo crear el anticipo')->body(collect($e->errors())->flatten()->implode(' '))->send();
                        $action->halt();
                    }
                    $action->redirect(ComprobanteResource::getUrl('edit', ['record' => $borrador]));
                }),
            Action::make('anular')
                ->label('Anular pedido')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->visible(fn (Pedido $record) => $record->anulable() && self::canCreate())
                ->requiresConfirmation()
                ->modalDescription(fn (Pedido $record) => $record->reserva_stock ? 'Se libera el stock reservado.' : 'El pedido quedará anulado.')
                ->action(function (Pedido $record, Action $action) {
                    try {
                        app(PedidoService::class)->anular($record);
                    } catch (ValidationException $e) {
                        Notification::make()->danger()->title('No se pudo anular')->body(collect($e->errors())->flatten()->implode(' '))->send();
                        $action->halt();
                    }
                }),
        ];
    }

    /** @return Collection<int, Comprobante> the advances, then the final document */
    private static function comprobantes(Pedido $pedido): Collection
    {
        return $pedido->anticipos()->get()->toBase()->push($pedido->comprobante)->filter()->values();
    }

    /** The final draft comes first: it is the step that closes the order. */
    private static function borradorPendiente(Pedido $pedido): ?Comprobante
    {
        return self::comprobantes($pedido)->reverse()->first(fn (Comprobante $c) => $c->estado === EstadoComprobante::Borrador);
    }

    private static function enlace(Comprobante $c): string
    {
        return ComprobanteResource::getUrl($c->estado === EstadoComprobante::Borrador ? 'edit' : 'view', ['record' => $c]);
    }

    private static function importe(Pedido $pedido, BigDecimal $monto): string
    {
        return $pedido->moneda->simbolo().' '.number_format((float) (string) $monto, 2);
    }

    /** @return array<int, ToggleButtons|Select> */
    private static function camposDeComprobante(): array
    {
        return [
            ToggleButtons::make('tipo_comprobante')
                ->label('Tipo')
                ->inline()
                ->options(function (Pedido $record) {
                    $obligado = app(AnticipoService::class)->tipoObligado($record);
                    $tipos = $obligado ? [$obligado] : [TipoComprobante::Boleta, ...(Filament::getTenant()->permiteFacturas() ? [TipoComprobante::Factura] : [])];

                    return collect($tipos)->mapWithKeys(fn (TipoComprobante $t) => [$t->value => $t->getLabel()])->all();
                })
                ->helperText(fn (Pedido $record) => app(AnticipoService::class)->tipoObligado($record)
                    ? 'Los anticipos del pedido usan este tipo: SUNAT pide el mismo en todos.' : null)
                ->default(fn (Pedido $record) => self::tipoInicial($record)->value)
                ->required()
                ->live()
                ->afterStateUpdated(fn (Set $set, $state) => $set('serie_id', ComprobanteForm::serieDefecto(self::tipo($state)))),
            Select::make('serie_id')
                ->label('Serie')
                ->options(fn (Get $get) => ComprobanteForm::series(self::tipo($get('tipo_comprobante'))))
                ->default(fn (Pedido $record) => ComprobanteForm::serieDefecto(self::tipoInicial($record)))
                ->required(),
        ];
    }

    private static function tipoInicial(Pedido $pedido): TipoComprobante
    {
        return app(AnticipoService::class)->tipoObligado($pedido) ?? TipoComprobante::Boleta;
    }

    private static function tipo(mixed $valor): ?TipoComprobante
    {
        return $valor instanceof TipoComprobante ? $valor : TipoComprobante::tryFrom((string) $valor);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPedidos::route('/'),
            'create' => CreatePedido::route('/create'),
            'view' => ViewPedido::route('/{record}'),
        ];
    }
}
