<?php

namespace App\Filament\Resources\Comprobantes\Schemas;

use App\Enums\EstadoComprobante;
use App\Enums\MedioPago;
use App\Enums\Moneda;
use App\Enums\MotivoNotaCredito;
use App\Enums\Permiso;
use App\Enums\TipoAfectacionIgv;
use App\Enums\TipoComprobante;
use App\Enums\UnidadMedida;
use App\Filament\Resources\Clientes\ClienteResource;
use App\Filament\Resources\Comprobantes\Tables\ComprobantesTable;
use App\Models\Comprobante;
use App\Models\ComprobanteItem;
use App\Models\DetraccionCodigo;
use App\Models\Producto;
use App\Models\Serie;
use App\Services\Facturacion\CalculadoraTotales;
use App\Services\Facturacion\DetraccionService;
use App\Support\Permisos;
use App\Services\Ventas\AnticipoService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ComprobanteForm
{
    /** Splits the total in equal monthly instalments; the last one takes the rounding cents. */
    private static function dividirEnCuotas(): Action
    {
        return Action::make('dividirEnCuotas')
            ->label('Dividir en partes iguales')
            ->icon(Heroicon::OutlinedCalendarDays)
            ->color('gray')
            ->schema([
                TextInput::make('numero')->label('Número de cuotas')->integer()->minValue(1)->maxValue(36)->default(2)->required(),
                DatePicker::make('primera')->label('Vence la primera')->default(fn () => today()->addMonthNoOverflow()->toDateString())
                    ->minDate(fn () => today()->addDay())->required(),
            ])
            ->action(function (array $data, Get $get, Set $set, ?Comprobante $record) {
                // Instalments cover what the issuer collects: the total minus any detraction
                $total = BigDecimal::of((string) self::totales($get, $record)['total'])
                    ->minus(self::detraccion($get, $record)['detraccion_retenido'])
                    ->toScale(2, RoundingMode::HalfUp);
                $numero = (int) $data['numero'];
                $parte = $total->dividedBy($numero, 2, RoundingMode::Down);
                $cuotas = [];

                for ($i = 0; $i < $numero; $i++) {
                    $cuotas[(string) Str::uuid()] = [
                        'monto' => (string) ($i === $numero - 1 ? $total->minus($parte->multipliedBy($numero - 1)) : $parte),
                        'fecha' => Carbon::parse($data['primera'])->addMonthsNoOverflow($i)->toDateString(),
                    ];
                }

                $set('cuotas', $cuotas);
            });
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Section::make('Comprobante')
                    ->columnSpan(2)
                    ->columns(3)
                    ->schema([
                        ToggleButtons::make('tipo_comprobante')
                            ->label('Tipo')
                            // Sales and notes never mix: a note is opened from the document it modifies
                            ->options(fn (Get $get) => collect(TipoComprobante::cases())
                                ->filter(fn (TipoComprobante $t) => $t->esDeVenta() && $t->esNota() === (bool) self::tipo($get)?->esNota())
                                ->reject(fn (TipoComprobante $t) => $t === TipoComprobante::Factura && ! Filament::getTenant()?->permiteFacturas())
                                ->reject(fn (TipoComprobante $t) => $t->esNota() && ! Permisos::puede(Permiso::EmitirNotas))
                                ->reject(fn (TipoComprobante $t) => Permisos::soloNotasDeCredito() && $t !== TipoComprobante::NotaCredito)
                                ->mapWithKeys(fn (TipoComprobante $t) => [$t->value => $t->getLabel()]))
                            ->default(fn () => Permisos::soloNotasDeCredito() ? TipoComprobante::NotaCredito : TipoComprobante::Boleta)
                            ->inline()
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (Set $set, Get $get) {
                                $tipo = self::tipo($get);
                                $ref = $tipo?->esNota() ? self::referencia($get('comprobante_referencia_id')) : null;

                                // Switching between credit and debit note keeps the document being modified
                                if ($ref) {
                                    $datos = self::datosDesdeReferencia($ref, $tipo);
                                    $set('serie_id', $datos['serie_id']);
                                    $set('items', $datos['items']);
                                } else {
                                    $set('serie_id', self::serieDefecto($tipo));
                                    $set('comprobante_referencia_id', null);
                                }
                                $set('motivo_codigo', null);
                                $set('motivo_descripcion', null);
                            })
                            ->columnSpanFull(),
                        Select::make('serie_id')
                            ->label('Serie')
                            ->options(fn (Get $get) => self::series(self::tipo($get)))
                            ->default(fn () => self::serieDefecto(Permisos::soloNotasDeCredito() ? TipoComprobante::NotaCredito : TipoComprobante::Boleta))
                            ->required()
                            ->native(false)
                            ->helperText(fn (Get $get) => self::series(self::tipo($get)) === []
                                ? 'No hay series para este tipo. Créalas en Configuración → Series.' : null),
                        DatePicker::make('fecha_emision')
                            ->label('Fecha de emisión')
                            ->default(now())
                            ->maxDate(now())
                            ->minDate(today()->subDays((int) config('facturacion.dias_maximos_envio', 3)))
                            ->native(false)
                            ->displayFormat('d/m/Y')
                            ->required(),
                        Select::make('moneda')
                            ->options(Moneda::class)
                            ->disabled(fn (?Comprobante $record) => ! self::precioLibre() && $record?->tienePreciosPactados())
                            ->default(Moneda::Soles)
                            ->required()
                            ->live(),
                        Select::make('cliente_id')
                            ->label('Cliente')
                            ->relationship(
                                'cliente',
                                'razon_social',
                                fn (Builder $query) => $query->where('empresa_id', Filament::getTenant()?->id),
                            )
                            ->getOptionLabelFromRecordUsing(fn ($record) => $record->etiqueta)
                            ->searchable(['numero_documento', 'razon_social'])
                            ->preload()
                            ->required()
                            ->createOptionForm(Permisos::puede(Permiso::GestionarClientes) ? ClienteResource::campos() : null)
                            ->createOptionUsing(fn (array $data) => Filament::getTenant()->clientes()->create($data)->getKey())
                            ->helperText(fn (Get $get) => self::tipo($get) === TipoComprobante::Factura ? 'Las facturas requieren un cliente con RUC.' : null)
                            ->columnSpan(2),
                        ToggleButtons::make('forma_pago')
                            ->label('Forma de pago')
                            ->options(['Contado' => 'Contado', 'Credito' => 'Crédito'])
                            ->default('Contado')
                            ->inline()
                            ->live()
                            ->required(),
                        Select::make('medio_pago')
                            ->label('Medio de pago')
                            ->options(MedioPago::class)
                            ->default(MedioPago::Efectivo->value)
                            // Drafts saved before this field existed open with the usual choice instead of an error
                            ->formatStateUsing(fn ($state) => $state ?? MedioPago::Efectivo->value)
                            ->selectablePlaceholder(false)
                            ->helperText('Con este medio entra a la caja al emitir.')
                            ->visible(fn (Get $get) => $get('forma_pago') === 'Contado' && ! self::tipo($get)?->esNota())
                            ->required(),
                    ]),

                Section::make('Totales')
                    ->columnSpan(1)
                    // En celular los totales van al final, después de los productos
                    ->extraAttributes(['class' => 'qf-totales qf-al-final'])
                    ->schema([
                        TextEntry::make('resumen_gravadas')->inlineLabel()->label('Gravadas')
                            ->state(fn (Get $get, ?Comprobante $record) => self::monto($get, 'op_gravadas', $record)),
                        TextEntry::make('resumen_exoneradas')->inlineLabel()->label('Exoneradas')
                            ->state(fn (Get $get, ?Comprobante $record) => self::monto($get, 'op_exoneradas', $record))
                            ->visible(fn (Get $get) => self::totales($get)['op_exoneradas'] > 0),
                        TextEntry::make('resumen_inafectas')->inlineLabel()->label('Inafectas')
                            ->state(fn (Get $get, ?Comprobante $record) => self::monto($get, 'op_inafectas', $record))
                            ->visible(fn (Get $get) => self::totales($get)['op_inafectas'] > 0),
                        TextEntry::make('resumen_gratuitas')->inlineLabel()->label('Gratuitas')
                            ->state(fn (Get $get, ?Comprobante $record) => self::monto($get, 'op_gratuitas', $record))
                            ->visible(fn (Get $get) => self::totales($get)['op_gratuitas'] > 0),
                        TextEntry::make('resumen_igv')->inlineLabel()->label('IGV ('.((float) config('facturacion.igv') * 100).'%)')
                            ->state(fn (Get $get, ?Comprobante $record) => self::monto($get, 'igv', $record)),
                        TextEntry::make('resumen_anticipos')->inlineLabel()->label('Anticipos descontados')
                            ->state(fn (?Comprobante $record) => '- '.number_format((float) $record?->total_anticipos, 2))
                            ->visible(fn (?Comprobante $record) => (float) $record?->total_anticipos > 0),
                        TextEntry::make('resumen_total')->inlineLabel()->label('TOTAL')
                            ->state(fn (Get $get, ?Comprobante $record) => self::monto($get, 'total', $record))
                            ->size('lg')
                            ->weight('bold')
                            ->color('primary'),
                        TextEntry::make('resumen_detraccion')->inlineLabel()->label('Detracción')
                            ->state(fn (Get $get, ?Comprobante $record) => '- '.self::simbolo($get).' '.number_format((float) self::detraccion($get, $record)['detraccion_retenido'], 2))
                            ->visible(fn (Get $get) => self::conDetraccion($get)),
                        TextEntry::make('resumen_neto')->inlineLabel()->label('NETO A PAGAR')
                            ->state(fn (Get $get, ?Comprobante $record) => self::simbolo($get).' '.number_format(
                                (float) self::totales($get, $record)['total'] - (float) self::detraccion($get, $record)['detraccion_retenido'], 2))
                            ->weight('bold')
                            ->visible(fn (Get $get) => self::conDetraccion($get)),
                    ]),

                Section::make('Detracción')
                    ->key('detraccion-seccion')
                    ->visible(fn (Get $get) => self::tipo($get) === TipoComprobante::Factura)
                    ->columnSpanFull()
                    ->columns(3)
                    ->schema([
                        Toggle::make('sujeto_detraccion')
                            ->label('Sujeta a detracción')
                            ->helperText('Se activa sola si un producto tiene código de detracción y la operación supera S/ 700.')
                            ->inline(false)
                            ->live(),
                        Select::make('detraccion_codigo')
                            ->label('Bien o servicio (catálogo 54)')
                            ->options(fn () => DetraccionCodigo::opciones())
                            ->required()
                            ->visible(fn (Get $get) => (bool) $get('sujeto_detraccion'))
                            ->live(),
                        TextInput::make('tipo_cambio')
                            ->label('Tipo de cambio')
                            ->helperText('Venta SBS del día de emisión.')
                            ->numeric()->minValue(0.001)->step('0.001')
                            ->visible(fn (Get $get) => self::moneda($get) === Moneda::Dolares)
                            ->live(onBlur: true),
                        TextInput::make('detraccion_omitida_motivo')
                            ->label('¿Por qué no lleva detracción?')
                            ->maxLength(250)
                            ->required()
                            ->visible(fn (Get $get, ?Comprobante $record) => ! $get('sujeto_detraccion') && self::detraccionSugerida($get, $record))
                            ->columnSpan(2),
                        TextEntry::make('detraccion_deposito')
                            ->label('A depositar en el Banco de la Nación')
                            ->state(function (Get $get, ?Comprobante $record) {
                                $d = self::detraccion($get, $record);

                                return 'S/ '.number_format((float) $d['detraccion_monto'], 2).' ('.(float) $d['detraccion_porcentaje'].'%)';
                            })
                            ->visible(fn (Get $get) => (bool) $get('sujeto_detraccion')),
                    ]),

                Section::make('Documento que modifica')
                    ->description('Comprobante al que se aplica la nota de crédito o débito.')
                    ->visible(fn (Get $get) => self::tipo($get)?->esNota())
                    ->columnSpanFull()
                    ->columns(3)
                    ->schema([
                        Select::make('comprobante_referencia_id')
                            ->label('Comprobante de referencia')
                            // The list only preloads the latest ones; any accepted document can be searched
                            ->options(fn () => self::opcionesReferencia(self::referenciables()->limit(50)))
                            ->getSearchResultsUsing(fn (string $search) => self::opcionesReferencia(
                                self::referenciables()->where(fn (Builder $query) => $query
                                    ->where(fn (Builder $numero) => ComprobantesTable::buscarNumero($numero, $search))
                                    ->orWhereHas('cliente', fn (Builder $cliente) => $cliente
                                        ->where('razon_social', 'like', "%{$search}%")
                                        ->orWhere('numero_documento', 'like', "{$search}%")))
                                    ->limit(50)))
                            ->getOptionLabelUsing(fn ($value) => self::opcionesReferencia(self::referenciables()->whereKey($value))[$value] ?? null)
                            ->searchable()
                            ->required(fn (Get $get) => self::tipo($get)?->esNota())
                            ->live()
                            ->afterStateUpdated(fn (Set $set, Get $get, $state) => self::copiarReferencia($set, $get, $state)),
                        Select::make('motivo_codigo')
                            ->label('Motivo')
                            ->options(fn (Get $get) => self::tipo($get) === TipoComprobante::NotaDebito
                                ? ['01' => '01 - Intereses por mora', '02' => '02 - Aumento en el valor', '03' => '03 - Penalidades / otros conceptos']
                                : MotivoNotaCredito::disponibles())
                            ->required(fn (Get $get) => self::tipo($get)?->esNota())
                            ->helperText(fn (Get $get) => self::tipo($get) === TipoComprobante::NotaCredito
                                ? '01 anula la operación cuando el cliente ya tiene el comprobante (p. ej. lo usó para su crédito fiscal). '
                                    .'Si se emitió por error y el cliente no lo usó, corresponde la comunicación de baja, no una nota.'
                                : null)
                            ->live()
                            ->afterStateUpdated(function (Set $set, Get $get, $state) {
                                // Sugerir el sustento al elegir el motivo, sin pisar lo que el usuario ya escribió
                                $motivo = self::tipo($get) === TipoComprobante::NotaCredito ? MotivoNotaCredito::tryFrom((string) $state) : null;
                                if ($motivo && blank($get('motivo_descripcion'))) {
                                    $set('motivo_descripcion', $motivo->sustentoSugerido());
                                }
                            }),
                        TextInput::make('motivo_descripcion')
                            ->label('Sustento')
                            ->required(fn (Get $get) => self::tipo($get)?->esNota())
                            ->maxLength(250),
                    ]),

                Section::make('Cuotas')
                    ->key('cuotas-seccion')
                    ->description('Importe y fecha de cada pago. Deben sumar lo que queda por pagar.')
                    ->visible(fn (Get $get) => $get('forma_pago') === 'Credito' && ! self::tipo($get)?->esNota())
                    ->columnSpanFull()
                    ->headerActions([self::dividirEnCuotas()])
                    ->schema([
                        Repeater::make('cuotas')
                            ->hiddenLabel()
                            ->relationship('cuotas')
                            ->defaultItems(0)
                            ->minItems(1)
                            ->live()
                            ->addActionLabel('Agregar cuota')
                            ->table([
                                TableColumn::make('Importe')->markAsRequired(),
                                TableColumn::make('Vence')->markAsRequired(),
                            ])
                            ->schema([
                                TextInput::make('monto')->numeric()->minValue(0.01)->required(),
                                DatePicker::make('fecha')->native(false)->displayFormat('d/m/Y')->required(),
                            ]),
                    ]),

                Section::make('Detalle')
                    ->columnSpanFull()
                    ->schema([
                        Repeater::make('items')
                            ->hiddenLabel()
                            ->relationship('items')
                            ->orderColumn('orden')
                            // Quoted prices are locked for users who cannot change prices
                            ->disabled(fn (?Comprobante $record) => ! self::precioLibre() && $record?->tienePreciosPactados())
                            ->table([
                                TableColumn::make('Producto')->width('22%'),
                                TableColumn::make('Descripción')->markAsRequired(),
                                TableColumn::make('Unidad')->width('100px'),
                                TableColumn::make('Cant.')->width('90px')->markAsRequired(),
                                TableColumn::make('P. unit. (inc. IGV)')->width('130px')->markAsRequired(),
                                TableColumn::make('IGV')->width('130px'),
                                TableColumn::make('Total')->width('110px'),
                            ])
                            ->schema([
                                Select::make('producto_id')
                                    ->hiddenLabel()
                                    ->options(fn (Get $get) => self::productos($get('../../comprobante_referencia_id')))
                                    ->searchable()
                                    ->placeholder('Buscar...')
                                    ->extraFieldWrapperAttributes(['data-etiqueta' => 'Producto'])
                                    ->live()
                                    ->afterStateUpdated(function (Set $set, $state) {
                                        if ($producto = Producto::find($state)) {
                                            $set('codigo', $producto->codigo);
                                            $set('descripcion', $producto->descripcion);
                                            $set('unidad_medida', $producto->unidad_medida);
                                            $set('precio_unitario', $producto->precioConIgv());
                                            $set('tipo_afectacion_igv', $producto->tipo_afectacion_igv);
                                        }
                                    }),
                                TextInput::make('descripcion')->hiddenLabel()->required()->maxLength(255)->placeholder('Descripción')
                                    ->readOnly(fn () => ! self::precioLibre())
                                    ->extraFieldWrapperAttributes(['data-etiqueta' => 'Descripción']),
                                Select::make('unidad_medida')->hiddenLabel()
                                    ->options(collect(UnidadMedida::cases())->mapWithKeys(fn ($u) => [$u->value => $u->value]))
                                    ->default(UnidadMedida::Unidad->value)
                                    ->extraFieldWrapperAttributes(['data-etiqueta' => 'Unidad'])
                                    ->required()
                                    ->selectablePlaceholder(false),
                                TextInput::make('cantidad')->hiddenLabel()
                                    ->numeric()->minValue(0.0001)->default(1)->required()
                                    ->placeholder('Cant.')
                                    ->extraFieldWrapperAttributes(['data-etiqueta' => 'Cantidad'])
                                    ->live(onBlur: true),
                                TextInput::make('precio_unitario')->hiddenLabel()
                                    ->numeric()->minValue(0)->step('0.01')->required()
                                    ->placeholder('Precio')
                                    ->readOnly(fn () => ! self::precioLibre())
                                    ->extraFieldWrapperAttributes(['data-etiqueta' => 'Precio unitario (con IGV)'])
                                    ->live(onBlur: true),
                                Select::make('tipo_afectacion_igv')->hiddenLabel()
                                    ->options([
                                        TipoAfectacionIgv::Gravado->value => 'Gravado',
                                        TipoAfectacionIgv::Exonerado->value => 'Exonerado',
                                        TipoAfectacionIgv::Inafecto->value => 'Inafecto',
                                        TipoAfectacionIgv::GravadoGratuito->value => 'Gratuito',
                                    ])
                                    ->default(TipoAfectacionIgv::Gravado->value)
                                    ->disabled(fn () => ! self::precioLibre())
                                    ->dehydrated()
                                    ->extraFieldWrapperAttributes(['data-etiqueta' => 'IGV'])
                                    ->required()
                                    ->selectablePlaceholder(false)
                                    ->live(),
                                TextEntry::make('total_linea')->hiddenLabel()
                                    ->state(fn (Get $get) => self::totalLinea($get))
                                    ->alignEnd(),
                                TextInput::make('codigo')->hidden()->dehydrated(),
                            ])
                            ->mutateRelationshipDataBeforeCreateUsing(fn (array $data) => self::calcularItem($data))
                            ->mutateRelationshipDataBeforeSaveUsing(fn (array $data) => self::calcularItem($data))
                            ->defaultItems(1)
                            ->minItems(1)
                            // Removing a line does not count as an edit of the page data
                            ->deleteAction(fn (Action $action) => $action->after(fn (object $livewire) => self::sincronizarDetraccion($livewire, 'items')))
                            ->addActionLabel('Agregar ítem')
                            ->live(),
                    ]),

                Grid::make(1)->columnSpanFull()->schema([
                    Textarea::make('observaciones')->rows(2)->maxLength(500),
                ]),
            ]);
    }

    // ───────────────────────── helpers ─────────────────────────

    /** Las notas copian ítems de un comprobante ya emitido; solo las emite quien tiene ese permiso */
    private static function esNotaActual(): bool
    {
        return Permisos::puede(Permiso::EmitirNotas);
    }

    public static function tipo(Get $get): ?TipoComprobante
    {
        $v = $get('tipo_comprobante');

        return $v instanceof TipoComprobante ? $v : TipoComprobante::tryFrom((string) $v);
    }

    /** @return array<int,string> */
    public static function series(?TipoComprobante $tipo): array
    {
        $tenant = Filament::getTenant();
        if (! $tipo || ! $tenant) {
            return [];
        }

        $variasSucursales = $tenant->sucursales()->where('activo', true)->count() > 1;

        return $tenant->series()
            ->with('sucursal')
            ->where('tipo_comprobante', $tipo)
            ->where('activo', true)
            ->orderBy('serie')
            ->get()
            ->mapWithKeys(fn ($s) => [$s->id => $s->serie.($variasSucursales && $s->sucursal ? ' · '.$s->sucursal->nombre : '')])
            ->all();
    }

    public static function serieDefecto(?TipoComprobante $tipo): ?int
    {
        return array_key_first(self::series($tipo));
    }

    /** ¿El usuario puede escribir precios y descripciones libres? (solo quien gestiona productos) */
    public static function precioLibre(): bool
    {
        return Permisos::puede(Permiso::GestionarProductos);
    }

    public static function calcularItem(array $data): array
    {
        // Sin ese permiso, lo que valga viene SIEMPRE del catálogo, sin importar lo que mande el navegador
        if (! self::precioLibre() && ! self::esNotaActual()) {
            $producto = Producto::query()->where('empresa_id', Filament::getTenant()?->id)->where('activo', true)
                ->find($data['producto_id'] ?? null);

            if (! $producto) {
                throw ValidationException::withMessages([
                    'data.items' => 'Elige cada producto del catálogo: tu usuario no puede vender ítems escritos a mano.',
                ]);
            }

            $data = array_merge($data, [
                'codigo' => $producto->codigo,
                'descripcion' => $producto->descripcion,
                'unidad_medida' => $producto->unidad_medida->value,
                'precio_unitario' => $producto->precioConIgv(),
                'tipo_afectacion_igv' => $producto->tipo_afectacion_igv->value,
            ]);
        }

        $calculo = app(CalculadoraTotales::class)->calcularItem(
            $data['cantidad'] ?? 0,
            $data['precio_unitario'] ?? 0,
            $data['tipo_afectacion_igv'] ?? TipoAfectacionIgv::Gravado,
        );

        return array_merge($data, $calculo);
    }

    /** Totales en vivo del formulario (lo definitivo se recalcula en el servidor al guardar). */
    public static function totales(Get|Closure $get, ?Comprobante $record = null): array
    {
        $calc = app(CalculadoraTotales::class);
        $items = [];

        foreach ($get('items') ?? [] as $item) {
            if (blank($item['tipo_afectacion_igv'] ?? null)) {
                continue;
            }
            $afectacion = $item['tipo_afectacion_igv'];
            $items[] = ['tipo_afectacion_igv' => $afectacion]
                + $calc->calcularItem($item['cantidad'] ?? 0, $item['precio_unitario'] ?? 0, $afectacion);
        }

        $totales = $calc->calcularTotales($items);

        // Advances already deducted on the saved draft
        foreach ($record?->anticiposAplicados ?? [] as $a) {
            $campo = ['10' => 'op_gravadas', '20' => 'op_exoneradas', '30' => 'op_inafectas'][$a->tipo_afectacion_igv->value];
            foreach ([$campo => $a->valor, 'igv' => $a->igv, 'total' => $a->total] as $clave => $menos) {
                $totales[$clave] = (string) BigDecimal::of($totales[$clave])->minus($menos)->toScale(2);
            }
        }

        return $totales;
    }

    private static function moneda(Get $get): ?Moneda
    {
        $m = $get('moneda');

        return $m instanceof Moneda ? $m : Moneda::tryFrom((string) $m);
    }

    private static function conDetraccion(Get $get): bool
    {
        return self::tipo($get) === TipoComprobante::Factura && $get('sujeto_detraccion');
    }

    /**
     * The document on screen, as far as the detraction rules need it.
     *
     * @param  array<string, mixed>  $data
     * @return array{Comprobante, Collection<int, ComprobanteItem>}
     */
    private static function enPantalla(array $data, string $total, ?Comprobante $record): array
    {
        $c = new Comprobante([
            'empresa_id' => Filament::getTenant()->id,
            'tipo_comprobante' => $data['tipo_comprobante'] ?? null,
            'moneda' => $data['moneda'] ?? Moneda::Soles,
            'tipo_cambio' => is_numeric($data['tipo_cambio'] ?? null) ? $data['tipo_cambio'] : null,
            'total' => $total,
            'total_anticipos' => $record?->total_anticipos ?? 0,
            'es_anticipo' => (bool) $record?->es_anticipo,
            'pedido_anticipo_id' => $record?->pedido_anticipo_id,
            'sujeto_detraccion' => (bool) ($data['sujeto_detraccion'] ?? false),
            'detraccion_codigo' => $data['detraccion_codigo'] ?? null,
            'detraccion_omitida_motivo' => $data['detraccion_omitida_motivo'] ?? null,
        ]);
        $c->setRelation('empresa', Filament::getTenant());

        // A saved draft is found by its order, when it has one
        if ($record) {
            $c->id = $record->id;
            $c->exists = true;
        }

        $items = collect($data['items'] ?? [])->values()
            ->map(fn (array $item) => new ComprobanteItem(['producto_id' => $item['producto_id'] ?? null]));

        return [$c, $items];
    }

    /** @return array<string, mixed> */
    private static function datosDetraccion(Get $get): array
    {
        return collect(['tipo_comprobante', 'moneda', 'tipo_cambio', 'sujeto_detraccion', 'detraccion_codigo', 'detraccion_omitida_motivo', 'items'])
            ->mapWithKeys(fn (string $campo) => [$campo => $get($campo)])->all();
    }

    /** @return array<string, mixed> detraction figures for what is on screen */
    public static function detraccion(Get $get, ?Comprobante $record = null): array
    {
        [$c, $items] = self::enPantalla(self::datosDetraccion($get), self::totales($get, $record)['total'], $record);

        return app(DetraccionService::class)->calcular($c, $items);
    }

    private static function detraccionSugerida(Get $get, ?Comprobante $record): bool
    {
        [$c, $items] = self::enPantalla(self::datosDetraccion($get), self::totales($get, $record)['total'], $record);

        return app(DetraccionService::class)->sugerida($c, $items);
    }

    /** Runs after any change on the page: proposes the code and turns the switch on or off. */
    public static function sincronizarDetraccion(object $page, string $key): void
    {
        $data = $page->data;
        $record = $page->record ?? null;
        $record = $record instanceof Comprobante ? $record : null;
        $totales = self::totales(fn (string $campo) => $data[$campo] ?? null, $record);
        [$c, $items] = self::enPantalla($data, $totales['total'], $record);
        $servicio = app(DetraccionService::class);

        if ($c->tipo_comprobante !== TipoComprobante::Factura) {
            $page->data['sujeto_detraccion'] = false;

            return;
        }

        $codigos = $servicio->codigos($c, $items);
        $propuesto = $codigos->count() === 1 ? $codigos->first() : null;

        $sujeto = (bool) ($data['sujeto_detraccion'] ?? false);

        // The products changed: what was proposed for the old ones no longer holds
        if ($key === 'items' || str_ends_with($key, 'producto_id')) {
            $page->data['detraccion_codigo'] = $data['detraccion_codigo'] = $propuesto;
            if ($codigos->isEmpty() && $sujeto) {
                $page->data['sujeto_detraccion'] = $sujeto = false;
            }
        }

        if ($key !== 'sujeto_detraccion') {
            if (! $sujeto && blank($data['detraccion_omitida_motivo'] ?? null) && $servicio->sugerida($c, $items)) {
                $page->data['sujeto_detraccion'] = $sujeto = true;
                Notification::make()->info()
                    ->title('Factura sujeta a detracción')
                    ->body('Se activó porque el servicio está sujeto y la operación supera S/ 700.')
                    ->send();
            } elseif ($sujeto && $c->moneda === Moneda::Soles && ! $servicio->superaMinimo($c)) {
                $page->data['sujeto_detraccion'] = $sujeto = false;
            }
        }

        if ($sujeto && blank($page->data['detraccion_codigo'] ?? null) && $propuesto) {
            $page->data['detraccion_codigo'] = $propuesto;
        }
    }

    public static function monto(Get $get, string $clave, ?Comprobante $record = null): string
    {
        return self::simbolo($get).' '.number_format((float) self::totales($get, $record)[$clave], 2);
    }

    private static function simbolo(Get $get, string $prefijo = ''): string
    {
        $m = $get($prefijo.'moneda');
        $m = $m instanceof Moneda ? $m : Moneda::tryFrom((string) $m);

        return $m?->simbolo() ?? 'S/';
    }

    public static function totalLinea(Get $get): string
    {
        if (blank($get('tipo_afectacion_igv'))) {
            return '-';
        }
        $c = app(CalculadoraTotales::class)
            ->calcularItem($get('cantidad') ?? 0, $get('precio_unitario') ?? 0, $get('tipo_afectacion_igv'));

        return self::simbolo($get, '../../').' '.number_format((float) $c['total'], 2);
    }

    /** Accepted invoices and receipts of the current company, newest first. */
    private static function referenciables(): Builder
    {
        return Comprobante::query()
            ->with('cliente')
            ->where('empresa_id', Filament::getTenant()?->id)
            ->whereIn('tipo_comprobante', [TipoComprobante::Factura, TipoComprobante::Boleta])
            ->whereIn('estado', [EstadoComprobante::Aceptado, EstadoComprobante::Observado])
            ->latest('fecha_emision')
            ->latest('id');
    }

    /** @return array<int, string> */
    private static function opcionesReferencia(Builder $query): array
    {
        return $query->get()
            ->mapWithKeys(fn (Comprobante $c) => [$c->id => "{$c->numero} · {$c->cliente->razon_social} · {$c->total}"])
            ->all();
    }

    /** Active products, plus those already sold in the document a note modifies. */
    private static function productos(mixed $referenciaId): array
    {
        $vendidos = self::referencia($referenciaId)?->items->pluck('producto_id')->filter() ?? collect();

        return Producto::query()
            ->where('empresa_id', Filament::getTenant()?->id)
            ->where(fn (Builder $query) => $query->where('activo', true)->orWhereIn('id', $vendidos))
            ->orderBy('descripcion')
            ->pluck('descripcion', 'id')
            ->all();
    }

    /** The referenced document, only if it belongs to the current company: the id comes from the browser. */
    private static function referencia(mixed $id): ?Comprobante
    {
        return $id ? Comprobante::with('items')->where('empresa_id', Filament::getTenant()?->id)->find($id) : null;
    }

    /** Al elegir el comprobante de referencia de una nota, copia cliente, moneda, serie e ítems. */
    private static function copiarReferencia(Set $set, Get $get, $id): void
    {
        $ref = self::referencia($id);
        if (! $ref) {
            return;
        }

        foreach (self::datosDesdeReferencia($ref, self::tipo($get) ?? TipoComprobante::NotaCredito) as $campo => $valor) {
            if ($campo !== 'tipo_comprobante' && $campo !== 'comprobante_referencia_id') {
                $set($campo, $valor);
            }
        }
    }

    /** Datos iniciales de una nota de crédito/débito a partir del comprobante que modifica. */
    public static function datosDesdeReferencia(Comprobante $ref, TipoComprobante $tipo): array
    {
        // Serie de la nota que empiece con la misma letra (F para facturas, B para boletas)
        $series = self::series($tipo);
        $mismaLetra = collect($series)->filter(fn ($s) => str_starts_with($s, $ref->serie[0]));
        // Entre las series posibles, mejor la de la misma sucursal que el comprobante que se corrige
        $deSuSucursal = $ref->serieRelacion?->sucursal_id
            ? $mismaLetra->filter(fn ($s, $id) => Serie::query()->whereKey($id)->where('sucursal_id', $ref->serieRelacion->sucursal_id)->exists())
            : collect();
        $serieId = ($deSuSucursal->isNotEmpty() ? $deSuSucursal : $mismaLetra)->keys()->first();

        $items = [];
        // A debit note is a new charge (interest, penalty...): copying the sale would bill it twice
        $copiar = $tipo === TipoComprobante::NotaDebito ? [] : $ref->items;
        foreach ($copiar as $i) {
            $items['item-'.$i->id] = [
                'producto_id' => $i->producto_id,
                'codigo' => $i->codigo,
                'descripcion' => $i->descripcion,
                'unidad_medida' => $i->unidad_medida->value,
                'cantidad' => (string) $i->cantidad,
                'precio_unitario' => (string) $i->precio_unitario,
                'tipo_afectacion_igv' => $i->tipo_afectacion_igv->value,
            ];
        }

        if ($tipo === TipoComprobante::NotaCredito) {
            $items = app(AnticipoService::class)->lineasNetas($ref, $items);
        }

        if ($tipo === TipoComprobante::NotaDebito) {
            $items['item-new'] = [
                'producto_id' => null, 'codigo' => null, 'descripcion' => null, 'precio_unitario' => null,
                'unidad_medida' => UnidadMedida::Unidad->value, 'cantidad' => '1',
                'tipo_afectacion_igv' => TipoAfectacionIgv::Gravado->value,
            ];
        }

        return [
            'tipo_comprobante' => $tipo,
            'comprobante_referencia_id' => $ref->id,
            'serie_id' => $serieId,
            'cliente_id' => $ref->cliente_id,
            'moneda' => $ref->moneda,
            'forma_pago' => 'Contado',
            'items' => $items,
        ];
    }
}
