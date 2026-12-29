<?php

namespace App\Filament\Resources\Cotizaciones;

use App\Enums\EstadoCotizacion;
use App\Enums\Permiso;
use App\Enums\TipoComprobante;
use App\Filament\Concerns\EtiquetasEnEspanol;
use App\Filament\Resources\Comprobantes\ComprobanteResource;
use App\Filament\Resources\Comprobantes\Schemas\ComprobanteForm;
use App\Filament\Resources\Cotizaciones\Pages\CreateCotizacion;
use App\Filament\Resources\Cotizaciones\Pages\ListCotizaciones;
use App\Filament\Resources\Cotizaciones\Pages\ViewCotizacion;
use App\Filament\Resources\Cotizaciones\Schemas\CotizacionForm;
use App\Filament\Resources\Pedidos\PedidoResource;
use App\Models\Cotizacion;
use App\Services\Cotizaciones\CotizacionService;
use App\Services\Pedidos\PedidoService;
use App\Support\Permisos;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class CotizacionResource extends Resource
{
    use EtiquetasEnEspanol;

    protected static ?string $model = Cotizacion::class;

    protected static ?string $slug = 'cotizaciones';

    protected static string|BackedEnum|null $navigationIcon = null;

    protected static string|UnitEnum|null $navigationGroup = 'Preventa';

    protected static ?string $navigationLabel = 'Cotizaciones';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'cotización';

    protected static ?string $pluralModelLabel = 'cotizaciones';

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
        return CotizacionForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make()->columns(3)->schema([
                TextEntry::make('cliente.razon_social')->label('Cliente')->columnSpan(2),
                TextEntry::make('situacion')->label('Estado')->badge()->state(fn (Cotizacion $record) => $record->situacion()),
                TextEntry::make('fecha')->date('d/m/Y'),
                TextEntry::make('valida_hasta')->label('Válida hasta')->date('d/m/Y'),
                TextEntry::make('total')->formatStateUsing(fn ($state, Cotizacion $record) => $record->moneda->simbolo().' '.number_format((float) $state, 2))->weight('bold'),
                TextEntry::make('basadaEn.codigo')->label('Basada en')->placeholder('—')
                    ->url(fn (Cotizacion $record) => $record->basadaEn ? self::getUrl('view', ['record' => $record->basadaEn]) : null),
                TextEntry::make('comprobante')->label('Convertida en')->placeholder('—')->color('primary')
                    ->state(fn (Cotizacion $record) => $record->convertidaEn())
                    ->url(fn (Cotizacion $record) => self::urlConversion($record)),
                TextEntry::make('observaciones')->label('Condiciones')->placeholder('—')->columnSpanFull(),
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
            ->modifyQueryUsing(fn ($query) => $query->with(['comprobante', 'pedidoVigente']))
            ->columns([
                TextColumn::make('fecha')->date('d/m/Y')->sortable(),
                TextColumn::make('numero')->label('Número')->weight('bold')->searchable()
                    ->formatStateUsing(fn (Cotizacion $record) => $record->codigo),
                TextColumn::make('cliente.razon_social')->label('Cliente')->wrap()->searchable(),
                TextColumn::make('valida_hasta')->label('Válida hasta')->date('d/m/Y')->visibleFrom('md'),
                TextColumn::make('total')->alignEnd()
                    ->formatStateUsing(fn ($state, Cotizacion $record) => $record->moneda->simbolo().' '.number_format((float) $state, 2)),
                TextColumn::make('situacion')->label('Estado')->badge()->state(fn (Cotizacion $record) => $record->situacion()),
                TextColumn::make('convertida_en')->label('Convertida en')->placeholder('—')->color('primary')
                    ->state(fn (Cotizacion $record) => $record->convertidaEn())
                    ->url(fn (Cotizacion $record) => self::urlConversion($record)),
            ])
            ->defaultSort('id', 'desc')
            ->recordActions([
                self::accionVistaPrevia(),
                ActionGroup::make([
                    ViewAction::make(),
                    ...self::acciones(),
                ]),
            ]);
    }

    public static function accionVistaPrevia(): Action
    {
        return Action::make('vistaPrevia')
            ->label('Vista previa')
            ->icon(Heroicon::OutlinedEye)
            ->iconButton()
            ->tooltip('Vista previa')
            ->slideOver()
            ->modalWidth(Width::FiveExtraLarge)
            ->modalHeading(fn (Cotizacion $record) => $record->codigo)
            ->modalContent(fn (Cotizacion $record) => view('filament.comprobantes.vista-previa', ['url' => route('cotizaciones.imprimir', $record), 'titulo' => 'Vista previa de la cotización']))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Cerrar');
    }

    /** Shared by the list and the detail page. */
    public static function acciones(): array
    {
        return [
            Action::make('convertir')
                ->label('Convertir a comprobante')
                ->icon(Heroicon::OutlinedDocumentCheck)
                ->color('success')
                ->visible(fn (Cotizacion $record) => $record->convertible() && self::canCreate())
                ->modalDescription(fn (Cotizacion $record) => $record->vencida()
                    ? "Esta cotización venció el {$record->valida_hasta->format('d/m/Y')}. Se usarán los precios cotizados."
                    : 'Se creará un borrador con los precios cotizados para que lo revises antes de emitir.')
                ->modalSubmitActionLabel('Crear borrador')
                ->schema([
                    ToggleButtons::make('tipo_comprobante')
                        ->label('Tipo')
                        ->inline()
                        ->options(fn () => [TipoComprobante::Boleta->value => TipoComprobante::Boleta->getLabel()]
                            + (Filament::getTenant()->permiteFacturas() ? [TipoComprobante::Factura->value => TipoComprobante::Factura->getLabel()] : []))
                        ->default(TipoComprobante::Boleta->value)
                        ->required()
                        ->live()
                        ->afterStateUpdated(fn (Set $set, $state) => $set('serie_id', ComprobanteForm::serieDefecto(self::tipo($state)))),
                    Select::make('serie_id')
                        ->label('Serie')
                        ->options(fn (Get $get) => ComprobanteForm::series(self::tipo($get('tipo_comprobante'))))
                        ->default(fn () => ComprobanteForm::serieDefecto(TipoComprobante::Boleta))
                        ->required(),
                ])
                ->action(function (Cotizacion $record, array $data, Action $action) {
                    try {
                        $borrador = app(CotizacionService::class)->convertir($record, self::tipo($data['tipo_comprobante']), (int) $data['serie_id']);
                    } catch (ValidationException $e) {
                        Notification::make()->danger()->title('No se pudo convertir')->body(collect($e->errors())->flatten()->implode(' '))->send();
                        $action->halt();
                    }
                    $action->redirect(ComprobanteResource::getUrl('edit', ['record' => $borrador]));
                }),
            Action::make('generarPedido')
                ->label('Generar pedido')
                ->icon(Heroicon::OutlinedClipboardDocumentList)
                ->visible(fn (Cotizacion $record) => $record->convertible() && self::canCreate())
                ->requiresConfirmation()
                ->modalDescription('El pedido conserva los ítems y precios cotizados.')
                ->action(function (Cotizacion $record, Action $action) {
                    try {
                        $pedido = app(PedidoService::class)->desdeCotizacion($record);
                    } catch (ValidationException $e) {
                        Notification::make()->danger()->title('No se pudo generar el pedido')->body(collect($e->errors())->flatten()->implode(' '))->send();
                        $action->halt();
                    }
                    $action->redirect(PedidoResource::getUrl('view', ['record' => $pedido]));
                }),
            Action::make('nuevaVersion')
                ->label('Corregir')
                ->icon(Heroicon::OutlinedArrowPath)
                ->visible(fn (Cotizacion $record) => $record->comprobante_id === null && $record->pedidoVigente === null
                    && $record->estado !== EstadoCotizacion::Reemplazada && self::canCreate())
                ->url(fn (Cotizacion $record) => self::getUrl('create', ['basada' => $record->id, 'version' => 1])),
            Action::make('duplicar')
                ->label('Duplicar')
                ->icon(Heroicon::OutlinedDocumentDuplicate)
                ->visible(fn () => self::canCreate())
                ->url(fn (Cotizacion $record) => self::getUrl('create', ['basada' => $record->id])),
            Action::make('rechazar')
                ->label('Marcar como rechazada')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->visible(fn (Cotizacion $record) => $record->convertible() && self::canCreate())
                ->requiresConfirmation()
                ->action(fn (Cotizacion $record) => app(CotizacionService::class)->rechazar($record)),
        ];
    }

    private static function urlConversion(Cotizacion $record): ?string
    {
        return match (true) {
            $record->comprobante !== null => ComprobanteResource::getUrl('view', ['record' => $record->comprobante]),
            $record->pedidoVigente !== null => PedidoResource::getUrl('view', ['record' => $record->pedidoVigente]),
            default => null,
        };
    }

    private static function tipo(mixed $valor): ?TipoComprobante
    {
        return $valor instanceof TipoComprobante ? $valor : TipoComprobante::tryFrom((string) $valor);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCotizaciones::route('/'),
            'create' => CreateCotizacion::route('/create'),
            'view' => ViewCotizacion::route('/{record}'),
        ];
    }
}
