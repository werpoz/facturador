<?php

namespace App\Filament\Resources\Compras\Schemas;

use App\Enums\FormaPagoCompra;
use App\Enums\MedioPago;
use App\Enums\TipoAfectacionIgv;
use App\Enums\TipoDocumentoCompra;
use App\Filament\Resources\Proveedores\ProveedorResource;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Services\Facturacion\CalculadoraTotales;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Throwable;

class CompraForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Section::make('Documento del proveedor')
                    ->columnSpan(2)
                    ->columns(2)
                    ->schema([
                        Select::make('proveedor_id')
                            ->label('Proveedor')
                            ->options(fn () => Proveedor::query()
                                ->where('empresa_id', Filament::getTenant()?->id)
                                ->orderBy('razon_social')
                                ->get()
                                ->mapWithKeys(fn (Proveedor $p) => [$p->id => $p->etiqueta]))
                            ->searchable()
                            ->required()
                            ->columnSpanFull()
                            ->createOptionForm(ProveedorResource::campos())
                            ->createOptionUsing(fn (array $data) => Filament::getTenant()->proveedores()->create($data)->getKey()),
                        Select::make('tipo_documento')
                            ->label('Tipo de documento')
                            ->options(TipoDocumentoCompra::class)
                            ->default(TipoDocumentoCompra::Factura)
                            ->selectablePlaceholder(false)
                            ->required(),
                        DatePicker::make('fecha_emision')
                            ->label('Fecha del documento')
                            ->default(today())
                            ->maxDate(today())
                            ->required()
                            ->live(),
                        TextInput::make('serie')->required()->maxLength(4)->alphaNum()->placeholder('F001'),
                        TextInput::make('numero')->label('Número')->required()->maxLength(8)->numeric()->placeholder('123'),
                    ]),

                Section::make('Pago')
                    ->columnSpan(1)
                    ->schema([
                        ToggleButtons::make('forma_pago')
                            ->label('Forma de pago')
                            ->options(FormaPagoCompra::class)
                            ->default(FormaPagoCompra::Contado)
                            ->inline()
                            ->required()
                            ->live(),
                        Select::make('medio_pago')
                            ->label('Pagado con')
                            ->options(MedioPago::class)
                            ->default(MedioPago::Efectivo)
                            ->selectablePlaceholder(false)
                            ->visible(fn (Get $get) => ! self::esCredito($get))
                            ->required(fn (Get $get) => ! self::esCredito($get)),
                        TextInput::make('referencia_pago')
                            ->label('N.° de operación')
                            ->maxLength(255)
                            ->visible(fn (Get $get) => ! self::esCredito($get)),
                        DatePicker::make('fecha_vencimiento')
                            ->label('Vence el')
                            ->visible(fn (Get $get) => self::esCredito($get))
                            ->required(fn (Get $get) => self::esCredito($get))
                            ->minDate(fn (Get $get) => $get('fecha_emision')),
                        TextEntry::make('resumen_total')->label('TOTAL')->inlineLabel()
                            ->state(fn (Get $get) => 'S/ '.self::totales($get)['total'])
                            ->size('lg')->weight('bold')->color('primary'),
                        TextEntry::make('resumen_igv')->label('IGV')->inlineLabel()
                            ->state(fn (Get $get) => 'S/ '.self::totales($get)['igv']),
                    ]),

                Section::make('Productos recibidos')
                    ->description('El costo es el que figura en el documento, con IGV incluido. Lo que controla stock se suma al inventario.')
                    ->columnSpanFull()
                    ->schema([
                        Repeater::make('items')
                            ->hiddenLabel()
                            ->table([
                                TableColumn::make('Producto')->markAsRequired(),
                                TableColumn::make('Cant.')->width('110px')->markAsRequired(),
                                TableColumn::make('Costo unit. (inc. IGV)')->width('150px')->markAsRequired(),
                                TableColumn::make('IGV')->width('140px'),
                                TableColumn::make('Total')->width('120px'),
                            ])
                            ->schema([
                                Select::make('producto_id')
                                    ->hiddenLabel()
                                    ->options(fn () => Producto::query()
                                        ->where('empresa_id', Filament::getTenant()?->id)
                                        ->where('activo', true)
                                        ->orderBy('descripcion')
                                        ->pluck('descripcion', 'id'))
                                    ->searchable()
                                    ->required()
                                    ->live()
                                    ->afterStateUpdated(function (Set $set, $state) {
                                        if ($producto = Producto::find($state)) {
                                            $afectacion = $producto->tipo_afectacion_igv instanceof TipoAfectacionIgv
                                                ? $producto->tipo_afectacion_igv : TipoAfectacionIgv::tryFrom((string) $producto->tipo_afectacion_igv);
                                            // Un producto que se regala al vender igual se compra gravado
                                            $set('tipo_afectacion_igv', $afectacion?->esGratuito() ? TipoAfectacionIgv::Gravado->value : $afectacion?->value);
                                        }
                                    }),
                                TextInput::make('cantidad')->hiddenLabel()
                                    ->numeric()->minValue(0.0001)->default(1)->required()
                                    ->live(onBlur: true),
                                TextInput::make('costo_unitario')->hiddenLabel()
                                    ->numeric()->minValue(0)->step('0.01')->required()
                                    ->live(onBlur: true),
                                Select::make('tipo_afectacion_igv')->hiddenLabel()
                                    ->options([
                                        TipoAfectacionIgv::Gravado->value => 'Gravado',
                                        TipoAfectacionIgv::Exonerado->value => 'Exonerado',
                                        TipoAfectacionIgv::Inafecto->value => 'Inafecto',
                                    ])
                                    ->default(TipoAfectacionIgv::Gravado->value)
                                    ->selectablePlaceholder(false)
                                    ->required()
                                    ->live(),
                                TextEntry::make('total_linea')->hiddenLabel()
                                    ->state(fn (Get $get) => self::linea($get)['total'] ?? '0.00')
                                    ->alignEnd(),
                            ])
                            ->defaultItems(1)
                            ->minItems(1)
                            ->addActionLabel('Agregar producto')
                            ->live(),
                    ]),

                Grid::make(1)->columnSpanFull()->schema([
                    Textarea::make('observaciones')->rows(2)->maxLength(500),
                ]),
            ]);
    }

    private static function esCredito(Get $get): bool
    {
        $v = $get('forma_pago');

        return ($v instanceof FormaPagoCompra ? $v : FormaPagoCompra::tryFrom((string) $v)) === FormaPagoCompra::Credito;
    }

    /** @return array<string, string>|null cálculo de una línea del repeater (null si está incompleta) */
    private static function linea(Get $get): ?array
    {
        $cantidad = $get('cantidad');
        $costo = $get('costo_unitario');
        if (! is_numeric($cantidad) || ! is_numeric($costo) || $cantidad <= 0 || $costo < 0) {
            return null;
        }

        try {
            return app(CalculadoraTotales::class)->calcularItem($cantidad, $costo, (string) ($get('tipo_afectacion_igv') ?: '10'));
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{igv:string, total:string} */
    private static function totales(Get $get): array
    {
        $calculadora = app(CalculadoraTotales::class);
        $lineas = [];
        foreach ((array) $get('items') as $item) {
            if (! is_numeric($item['cantidad'] ?? null) || ! is_numeric($item['costo_unitario'] ?? null) || $item['cantidad'] <= 0) {
                continue;
            }
            $afectacion = (string) (($item['tipo_afectacion_igv'] ?? null) ?: '10');
            try {
                $lineas[] = ['tipo_afectacion_igv' => $afectacion]
                    + $calculadora->calcularItem($item['cantidad'], $item['costo_unitario'], $afectacion);
            } catch (Throwable) {
                continue;
            }
        }
        $t = $calculadora->calcularTotales($lineas);

        return ['igv' => $t['igv'], 'total' => $t['total']];
    }
}
