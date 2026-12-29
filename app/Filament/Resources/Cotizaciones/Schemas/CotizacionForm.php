<?php

namespace App\Filament\Resources\Cotizaciones\Schemas;

use App\Enums\Moneda;
use App\Enums\Permiso;
use App\Enums\TipoAfectacionIgv;
use App\Enums\UnidadMedida;
use App\Filament\Resources\Clientes\ClienteResource;
use App\Filament\Resources\Comprobantes\Schemas\ComprobanteForm;
use App\Models\Producto;
use App\Services\Cotizaciones\CotizacionService;
use App\Support\Permisos;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

/** Only used to create: a saved quote or order is never edited. Orders reuse it. */
class CotizacionForm
{
    public static function configure(Schema $schema, bool $pedido = false): Schema
    {
        return $schema->columns(3)->components([
            Section::make($pedido ? 'Pedido' : 'Cotización')
                ->columnSpan(2)
                ->columns(3)
                ->schema([
                    Select::make('cliente_id')
                        ->label('Cliente')
                        ->options(fn () => Filament::getTenant()->clientes()->orderBy('razon_social')->get()
                            ->mapWithKeys(fn ($c) => [$c->id => $c->etiqueta]))
                        ->searchable()
                        ->required()
                        ->createOptionForm(Permisos::puede(Permiso::GestionarClientes) ? ClienteResource::campos() : null)
                        ->createOptionUsing(fn (array $data) => Filament::getTenant()->clientes()->create($data)->getKey())
                        ->columnSpanFull(),
                    DatePicker::make('valida_hasta')
                        ->label('Válida hasta')
                        ->visible(! $pedido)
                        ->default(fn () => today()->addDays(CotizacionService::DIAS_VALIDEZ))
                        ->minDate(today())
                        ->native(false)
                        ->displayFormat('d/m/Y')
                        ->required(),
                    Select::make('moneda')->options(Moneda::class)->default(Moneda::Soles)->required()->live(),
                    Select::make('sucursal_id')
                        ->label('Sucursal')
                        ->options(fn () => Filament::getTenant()->sucursales()->where('activo', true)->pluck('nombre', 'id'))
                        ->visible(fn () => Filament::getTenant()->sucursales()->where('activo', true)->count() > 1),
                ]),

            Section::make('Totales')
                ->columnSpan(1)
                ->extraAttributes(['class' => 'qf-totales qf-al-final'])
                ->schema([
                    TextEntry::make('resumen_gravadas')->inlineLabel()->label('Gravadas')
                        ->state(fn (Get $get) => ComprobanteForm::monto($get, 'op_gravadas')),
                    TextEntry::make('resumen_igv')->inlineLabel()->label('IGV')
                        ->state(fn (Get $get) => ComprobanteForm::monto($get, 'igv')),
                    TextEntry::make('resumen_total')->inlineLabel()->label('TOTAL')
                        ->state(fn (Get $get) => ComprobanteForm::monto($get, 'total'))
                        ->size('lg')->weight('bold')->color('primary'),
                ]),

            Section::make('Detalle')
                ->columnSpanFull()
                ->schema([
                    Repeater::make('items')
                        ->hiddenLabel()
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
                                ->options(fn () => Producto::query()
                                    ->where('empresa_id', Filament::getTenant()?->id)
                                    ->where('activo', true)
                                    ->orderBy('descripcion')
                                    ->pluck('descripcion', 'id'))
                                ->searchable()
                                ->placeholder('Buscar...')
                                ->live()
                                ->afterStateUpdated(function (Set $set, $state) {
                                    if ($producto = Filament::getTenant()->productos()->find($state)) {
                                        $set('codigo', $producto->codigo);
                                        $set('descripcion', $producto->descripcion);
                                        $set('unidad_medida', $producto->unidad_medida);
                                        $set('precio_unitario', $producto->precioConIgv());
                                        $set('tipo_afectacion_igv', $producto->tipo_afectacion_igv);
                                    }
                                }),
                            TextInput::make('descripcion')->hiddenLabel()->required()->maxLength(255)
                                ->readOnly(fn () => ! ComprobanteForm::precioLibre()),
                            Select::make('unidad_medida')->hiddenLabel()
                                ->options(collect(UnidadMedida::cases())->mapWithKeys(fn ($u) => [$u->value => $u->value]))
                                ->default(UnidadMedida::Unidad->value)
                                ->required()
                                ->selectablePlaceholder(false),
                            TextInput::make('cantidad')->hiddenLabel()
                                ->numeric()->minValue(0.0001)->default(1)->required()->live(onBlur: true),
                            TextInput::make('precio_unitario')->hiddenLabel()
                                ->numeric()->minValue(0)->step('0.0001')->required()
                                ->readOnly(fn () => ! ComprobanteForm::precioLibre())
                                ->live(onBlur: true),
                            Select::make('tipo_afectacion_igv')->hiddenLabel()
                                ->options([
                                    TipoAfectacionIgv::Gravado->value => 'Gravado',
                                    TipoAfectacionIgv::Exonerado->value => 'Exonerado',
                                    TipoAfectacionIgv::Inafecto->value => 'Inafecto',
                                    TipoAfectacionIgv::GravadoGratuito->value => 'Gratuito',
                                ])
                                ->default(TipoAfectacionIgv::Gravado->value)
                                ->disabled(fn () => ! ComprobanteForm::precioLibre())
                                ->dehydrated()
                                ->required()
                                ->selectablePlaceholder(false)
                                ->live(),
                            TextEntry::make('total_linea')->hiddenLabel()
                                ->state(fn (Get $get) => ComprobanteForm::totalLinea($get))
                                ->alignEnd(),
                            TextInput::make('codigo')->hidden()->dehydrated(),
                        ])
                        ->defaultItems(1)
                        ->minItems(1)
                        ->addActionLabel('Agregar ítem')
                        ->live(),
                ]),

            Textarea::make('observaciones')
                ->label('Condiciones')
                ->placeholder('Forma de pago, plazo de entrega, garantía...')
                ->rows(2)->maxLength(500)->columnSpanFull(),
        ]);
    }
}
