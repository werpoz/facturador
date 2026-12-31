<?php

namespace App\Filament\Resources\Productos;

use App\Enums\Permiso;
use App\Enums\TipoAfectacionIgv;
use App\Enums\TipoMovimientoStock;
use App\Enums\UnidadMedida;
use App\Filament\Concerns\AutorizaBorrado;
use App\Filament\Concerns\EtiquetasEnEspanol;
use App\Filament\Pages\Kardex;
use App\Filament\Resources\Productos\Pages\ManageProductos;
use App\Models\DetraccionCodigo;
use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Services\Inventario\Reservas;
use App\Services\Inventario\StockService;
use App\Support\Permisos;
use BackedEnum;
use Brick\Math\BigDecimal;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class ProductoResource extends Resource
{
    use AutorizaBorrado;
    use EtiquetasEnEspanol;

    protected static ?string $model = Producto::class;

    protected static string|BackedEnum|null $navigationIcon = null;

    protected static string|UnitEnum|null $navigationGroup = 'Productos/Servicios';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'producto / servicio';

    protected static ?string $pluralModelLabel = 'productos y servicios';

    protected static ?string $navigationLabel = 'Productos';

    protected static ?string $recordTitleAttribute = 'descripcion';

    public static function canViewAny(): bool
    {
        return Permisos::puede(Permiso::VerProductos);
    }

    public static function canCreate(): bool
    {
        return Permisos::puede(Permiso::GestionarProductos);
    }

    public static function canEdit(Model $record): bool
    {
        return Permisos::puede(Permiso::GestionarProductos);
    }

    public static function canDelete(Model $record): bool
    {
        return Permisos::puede(Permiso::GestionarProductos);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('codigo')->label('Código interno')->maxLength(30),
            TextInput::make('codigo_barras')->label('Código de barras')->maxLength(50)
                ->helperText('Opcional. Con el lector, el punto de venta lo encuentra al escanear.'),
            Select::make('unidad_medida')
                ->label('Unidad de medida')
                ->options(UnidadMedida::class)
                ->default(UnidadMedida::Unidad)
                ->searchable()
                ->live()
                ->required(),
            TextInput::make('nombre')->label('Nombre')->maxLength(150)->columnSpanFull()
                ->helperText('Opcional. Cómo lo llamas tú; la descripción es la que sale en el comprobante.'),
            TextInput::make('descripcion')->label('Descripción')->required()->maxLength(255)->columnSpanFull(),
            // Dos formas de poner el mismo precio: editar una recalcula la otra según la afectación
            TextInput::make('precio_unitario')
                ->label('Precio sin IGV')
                ->helperText('Es el que se guarda en el catálogo.')
                ->numeric()
                ->minValue(0)
                ->step('any')
                ->prefix('S/')
                ->required()
                ->formatStateUsing(fn ($state) => self::sinCerosDeSobra($state))
                ->live(onBlur: true)
                ->afterStateUpdated(fn (Get $get, Set $set, $state) => $set('precio_con_igv', self::convertir($state, $get('tipo_afectacion_igv'), true))),
            TextInput::make('precio_con_igv')
                ->label('Precio al cliente (con IGV)')
                ->helperText(fn (Get $get) => self::afectacion($get('tipo_afectacion_igv'))->pagaIgv()
                    ? 'Lo que paga el cliente. Si lo cambias, el precio sin IGV se ajusta.'
                    : 'Esta afectación no paga IGV: es el mismo precio.')
                ->numeric()
                ->minValue(0)
                ->step('0.01')
                ->prefix('S/')
                ->dehydrated(false)
                ->live(onBlur: true)
                ->afterStateHydrated(fn (TextInput $component, Get $get) => $component->state(self::convertir($get('precio_unitario'), $get('tipo_afectacion_igv'), true)))
                ->afterStateUpdated(fn (Get $get, Set $set, $state) => $set('precio_unitario', self::convertir($state, $get('tipo_afectacion_igv'), false))),
            Select::make('tipo_afectacion_igv')
                ->label('Afectación IGV')
                ->options(TipoAfectacionIgv::class)
                ->default(TipoAfectacionIgv::Gravado)
                ->live()
                // El precio sin IGV manda: al cambiar la afectación, lo que paga el cliente se recalcula
                ->afterStateUpdated(fn (Get $get, Set $set) => $set('precio_con_igv', self::convertir($get('precio_unitario'), $get('tipo_afectacion_igv'), true)))
                ->required(),
            Toggle::make('activo')->default(true)->inline(false),
            Select::make('detraccion_codigo')
                ->label('Código de detracción')
                ->options(fn () => DetraccionCodigo::opciones())
                ->placeholder('No sujeto a detracción')
                ->columnSpanFull(),

            Section::make('Inventario')
                // Services have no stock
                ->visible(fn (Get $get) => ! in_array($get('unidad_medida'), [UnidadMedida::Servicio, UnidadMedida::Servicio->value], true))
                ->columnSpanFull()
                ->columns(3)
                ->schema([
                    Toggle::make('controla_stock')
                        ->label('Controlar stock')
                        ->helperText('Actívalo para productos físicos. Déjalo apagado en servicios.')
                        ->default(true)
                        ->inline(false)
                        ->live(),
                    TextInput::make('stock')
                        ->label('Stock inicial')
                        ->helperText('Cuántas unidades tienes hoy.')
                        ->numeric()->minValue(0)->default(0)
                        ->visibleOn('create')
                        ->visible(fn ($get, string $operation) => $operation === 'create' && $get('controla_stock')),
                    TextInput::make('stock_minimo')
                        ->label('Avisarme cuando queden')
                        ->helperText('Opcional. Aparecerá en "Productos por reponer".')
                        ->numeric()->minValue(0)
                        ->visible(fn ($get) => (bool) $get('controla_stock')),
                    TextInput::make('ubicacion')
                        ->label('Ubicación en almacén')
                        ->helperText('Opcional, texto libre. Ej.: A2-N3-P2 (anaquel, nivel, posición).')
                        ->maxLength(50)
                        ->visible(fn ($get) => (bool) $get('controla_stock')),
                ]),
        ]);
    }

    private static function afectacion(mixed $valor): TipoAfectacionIgv
    {
        return $valor instanceof TipoAfectacionIgv ? $valor : (TipoAfectacionIgv::tryFrom((string) $valor) ?? TipoAfectacionIgv::Gravado);
    }

    /** Convierte entre precio base y precio al cliente para mostrarlo en el formulario (2 decimales el que ve el cliente, sin ceros de sobra el base). */
    private static function convertir(mixed $valor, mixed $afectacion, bool $sumar): ?string
    {
        if (! is_numeric($valor)) {
            return null;
        }

        $afectacion = self::afectacion($afectacion);
        $resultado = $sumar ? Producto::sumarIgv((string) $valor, $afectacion) : Producto::quitarIgv((string) $valor, $afectacion);

        return $sumar
            ? number_format((float) $resultado, 2, '.', '')
            : self::sinCerosDeSobra($resultado);
    }

    private static function sinCerosDeSobra(mixed $precio): ?string
    {
        if (! is_numeric($precio)) {
            return null;
        }

        $valor = BigDecimal::of((string) $precio)->strippedOfTrailingZeros();

        return (string) $valor->toScale(max(2, $valor->getScale()));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->addSelect(['reservado' => Reservas::lineas()
                ->whereColumn('pedido_items.producto_id', 'productos.id')
                ->selectRaw('sum(pedido_items.cantidad)')]))
            ->columns([
                TextColumn::make('codigo')->label('Código')->searchable()->toggleable()->visibleFrom('md'),
                TextColumn::make('codigo_barras')->label('Cód. barras')->searchable()->toggleable(isToggledHiddenByDefault: true)->visibleFrom('md'),
                TextColumn::make('ubicacion')->label('Ubicación')->searchable()->toggleable(isToggledHiddenByDefault: true)->visibleFrom('md'),
                TextColumn::make('nombre')->label('Nombre')->searchable()->wrap()->visibleFrom('md')->placeholder('—'),
                TextColumn::make('resumen')->label('Producto')->hiddenFrom('md')->wrap()
                    ->getStateUsing(fn (Producto $record) => $record->nombre ?: $record->descripcion)
                    ->description(fn (Producto $record) => collect([$record->codigo, $record->unidad_medida->value, $record->activo ? null : 'Inactivo'])->filter()->join(' · ')),
                TextColumn::make('descripcion')->label('Descripción')->searchable()->wrap()->visibleFrom('md'),
                TextColumn::make('unidad_medida')->label('Unidad')->formatStateUsing(fn ($state) => $state?->value)->visibleFrom('md'),
                TextColumn::make('precio_unitario')->label('Precio (sin IGV)')->money('PEN', locale: 'es_PE')->sortable(),
                TextColumn::make('precio_con_igv')->label('Precio de venta')->visibleFrom('md')
                    ->getStateUsing(fn (Producto $record) => (float) $record->precioConIgv())
                    ->money('PEN', locale: 'es_PE')
                    ->description(fn (Producto $record) => $record->tipo_afectacion_igv->pagaIgv() ? 'con IGV' : 'sin IGV'),
                TextColumn::make('tipo_afectacion_igv')->label('IGV')->badge()->visibleFrom('md')
                    ->formatStateUsing(fn (TipoAfectacionIgv $state) => match ($state) {
                        TipoAfectacionIgv::Gravado => 'Gravado',
                        TipoAfectacionIgv::GravadoGratuito => 'Gratuito',
                        TipoAfectacionIgv::Exonerado => 'Exonerado',
                        TipoAfectacionIgv::Inafecto => 'Inafecto',
                    }),
                TextColumn::make('stock')->label('Stock')->alignEnd()->sortable()->badge()
                    ->getStateUsing(fn (Producto $record) => ! $record->controla_stock ? null
                        : ($record->estaAgotado() ? 'Agotado' : StockService::fmt($record->stock)))
                    ->color(fn (Producto $record) => match (true) {
                        $record->estaAgotado() => 'danger',
                        $record->stockBajo() => 'warning',
                        default => 'success',
                    })
                    ->tooltip(fn (Producto $record) => $record->stockBajo() && ! $record->estaAgotado() ? 'Por debajo del mínimo ('.StockService::fmt($record->stock_minimo).')' : null)
                    ->description(fn (Producto $record) => $record->reservado > 0 ? StockService::fmt($record->reservado).' reservado' : null)
                    ->placeholder('—'),
                IconColumn::make('activo')->boolean()->visibleFrom('md'),
            ])
            ->filters([
                TernaryFilter::make('activo'),
                SelectFilter::make('stock')
                    ->label('Stock')
                    ->options(['reponer' => 'Por reponer (agotado o bajo)', 'agotado' => 'Agotado', 'con_stock' => 'Con stock'])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'reponer' => $query->where('controla_stock', true)
                            ->where(fn (Builder $q) => $q->where('stock', '<=', 0)->orWhereColumn('stock', '<=', 'stock_minimo')),
                        'agotado' => $query->where('controla_stock', true)->where('stock', '<=', 0),
                        'con_stock' => $query->where('controla_stock', true)->where('stock', '>', 0),
                        default => $query,
                    }),
            ])
            ->recordActions([ActionGroup::make([
                self::accionStock(),
                Action::make('kardex')
                    ->label('Ver movimientos')
                    ->icon('heroicon-o-arrows-up-down')
                    ->visible(fn (Producto $record) => $record->controla_stock)
                    ->url(fn (Producto $record) => Kardex::getUrl(['filters' => ['producto_id' => ['value' => $record->id]]])),
                EditAction::make(),
                DeleteAction::make()->hidden(fn (Producto $record) => $record->tieneHistorial()),
            ])])
            ->defaultSort('descripcion');
    }

    /** Ingreso, salida, merma o ajuste al conteo físico. Siempre deja su línea en el kardex. */
    public static function accionStock(): Action
    {
        return Action::make('stock')
            ->label('Ingresar / ajustar stock')
            ->icon('heroicon-o-archive-box-arrow-down')
            ->visible(fn (Producto $record) => $record->controla_stock && Permisos::puede(Permiso::GestionarProductos))
            ->modalHeading(fn (Producto $record) => $record->descripcion)
            ->modalDescription(fn (Producto $record) => 'Stock actual: '.StockService::fmt($record->stock).' '.$record->unidad_medida->value)
            ->modalSubmitActionLabel('Guardar')
            ->schema([
                Radio::make('tipo')
                    ->label('¿Qué pasó?')
                    ->options([
                        TipoMovimientoStock::Ingreso->value => 'Llegó mercadería',
                        TipoMovimientoStock::Salida->value => 'Salió mercadería (sin factura ni boleta)',
                        TipoMovimientoStock::Merma->value => 'Se perdió, dañó o venció',
                        TipoMovimientoStock::Ajuste->value => 'Conté y el stock es otro',
                    ])
                    ->default(TipoMovimientoStock::Ingreso->value)
                    ->required()
                    ->live(),
                TextInput::make('cantidad')
                    ->label(fn ($get) => match ($get('tipo')) {
                        TipoMovimientoStock::Merma->value => 'Cantidad que se perdió',
                        TipoMovimientoStock::Salida->value => 'Cantidad que sale',
                        TipoMovimientoStock::Ajuste->value => 'Stock real (lo que contaste)',
                        default => 'Cantidad que ingresa',
                    })
                    ->numeric()->minValue(0)->required(),
                TextInput::make('motivo')
                    ->label(fn ($get) => $get('tipo') === TipoMovimientoStock::Ingreso->value ? 'Nota (proveedor, guía…)' : 'Motivo')
                    ->required(fn ($get) => $get('tipo') !== TipoMovimientoStock::Ingreso->value)
                    ->maxLength(200),
            ])
            ->action(function (Producto $record, array $data) {
                $mov = self::registrarMovimiento($record, TipoMovimientoStock::from($data['tipo']), $data['cantidad'], $data['motivo'] ?? null);
                Notification::make()->success()
                    ->title('Stock actualizado: quedan '.StockService::fmt($mov->stock_resultante))
                    ->send();
            });
    }

    /** Records a manual movement from a modal, showing any refusal under its quantity field. */
    public static function registrarMovimiento(Producto $producto, TipoMovimientoStock $tipo, mixed $cantidad, ?string $motivo): MovimientoStock
    {
        try {
            return app(StockService::class)->registrarManual($producto, $tipo, $cantidad, $motivo);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages([
                'mountedActions.0.data.cantidad' => collect($e->errors())->flatten()->first(),
            ]);
        }
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageProductos::route('/'),
        ];
    }
}
