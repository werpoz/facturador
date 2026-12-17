<?php

namespace App\Filament\Resources\GuiasRemision\Schemas;

use App\Enums\ModalidadTraslado;
use App\Enums\MotivoTraslado;
use App\Enums\TipoComprobante;
use App\Enums\TipoDocumentoIdentidad;
use App\Enums\UnidadMedida;
use App\Models\Cliente;
use App\Models\Producto;
use App\Models\Serie;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class GuiaRemisionForm
{
    /** Punto de partida por defecto: la dirección de la sucursal de la serie. */
    public static function partidaDe(Serie $serie): array
    {
        $s = $serie->sucursal;

        return $s ? ['partida_ubigeo' => $s->ubigeo, 'partida_direccion' => $s->direccion] : [];
    }

    /** El estado de un select con enum puede llegar como texto o como el propio enum. */
    private static function valor(mixed $estado): mixed
    {
        return $estado instanceof \BackedEnum ? $estado->value : $estado;
    }

    public static function configure(Schema $schema): Schema
    {
        $ubigeo = fn (string $campo, string $etiqueta) => TextInput::make($campo)->label($etiqueta)
            ->required()->regex('/^\d{6}$/')->length(6)->inputMode('numeric')->placeholder('150101')
            ->validationMessages(['regex' => 'El ubigeo tiene 6 dígitos (por ejemplo 150101).']);

        return $schema->columns(1)->components([
            Hidden::make('comprobante_id'),

            Section::make('Traslado')->columns(['default' => 1, 'md' => 3])->schema([
                Select::make('serie_id')->label('Serie')->required()
                    ->options(fn () => Filament::getTenant()->series()->where('tipo_comprobante', TipoComprobante::Guia->value)->where('activo', true)
                        ->with('sucursal')->get()->mapWithKeys(fn (Serie $s) => [$s->id => $s->serie.' · '.$s->sucursal?->nombre]))
                    ->live()
                    ->afterStateUpdated(function (Set $set, ?int $state) {
                        $serie = $state ? Serie::with('sucursal')->find($state) : null;
                        foreach ($serie ? self::partidaDe($serie) : [] as $campo => $valor) {
                            $set($campo, $valor);
                        }
                    })
                    ->helperText('Si no hay series, créalas en Series con tipo "Guía de remisión remitente" (empiezan con T).'),
                DatePicker::make('fecha_emision')->label('Fecha de emisión')->required()->maxDate(today()),
                DatePicker::make('fecha_inicio_traslado')->label('Inicio del traslado')->required(),
                Select::make('motivo')->label('Motivo del traslado')->options(MotivoTraslado::class)->required()->live()->native(false),
                TextInput::make('motivo_descripcion')->label('Describe el motivo')->maxLength(250)
                    ->visible(fn (Get $get) => self::valor($get('motivo')) === MotivoTraslado::Otros->value)
                    ->required(fn (Get $get) => self::valor($get('motivo')) === MotivoTraslado::Otros->value),
                TextInput::make('peso_bruto')->label('Peso bruto total (kg)')->required()->numeric()->minValue(0.001)->step('0.001'),
                Hidden::make('unidad_peso')->default('KGM'),
            ]),

            Section::make('Destinatario')->columns(['default' => 1, 'md' => 3])->schema([
                Select::make('cliente_ayuda')->label('Buscar en mis clientes')->dehydrated(false)
                    ->searchable()->live()
                    ->getOptionLabelUsing(fn ($value) => Cliente::query()->where('empresa_id', Filament::getTenant()?->id)->find($value)?->etiqueta)
                    ->getSearchResultsUsing(fn (string $busqueda) => Cliente::query()->where('empresa_id', Filament::getTenant()?->id)
                        ->where(fn ($q) => $q->where('numero_documento', 'like', "%{$busqueda}%")->orWhere('razon_social', 'like', "%{$busqueda}%"))
                        ->limit(20)->get()->mapWithKeys(fn (Cliente $c) => [$c->id => $c->etiqueta]))
                    ->afterStateUpdated(function (Set $set, ?int $state) {
                        if ($c = $state ? Cliente::query()->where('empresa_id', Filament::getTenant()?->id)->find($state) : null) {
                            $set('destinatario_tipo_documento', $c->tipo_documento->value);
                            $set('destinatario_numero_documento', $c->numero_documento);
                            $set('destinatario_razon_social', $c->razon_social);
                        }
                    })->columnSpanFull(),
                Select::make('destinatario_tipo_documento')->label('Tipo de documento')->required()->native(false)
                    ->options([
                        TipoDocumentoIdentidad::Ruc->value => 'RUC',
                        TipoDocumentoIdentidad::Dni->value => 'DNI',
                        TipoDocumentoIdentidad::CarnetExtranjeria->value => 'Carnet de extranjería',
                        TipoDocumentoIdentidad::Pasaporte->value => 'Pasaporte',
                    ]),
                TextInput::make('destinatario_numero_documento')->label('Número')->required()->maxLength(15),
                TextInput::make('destinatario_razon_social')->label('Nombre o razón social')->required()->maxLength(250),
            ]),

            Section::make('Transporte')->columns(['default' => 1, 'md' => 3])->schema([
                Select::make('modalidad')->label('Modalidad')->options(ModalidadTraslado::class)->required()->live()->native(false)
                    ->columnSpanFull(),
                TextInput::make('transportista_ruc')->label('RUC del transportista')->maxLength(11)->regex('/^\d{11}$/')
                    ->visible(fn (Get $get) => self::valor($get('modalidad')) === ModalidadTraslado::Publico->value)
                    ->required(fn (Get $get) => self::valor($get('modalidad')) === ModalidadTraslado::Publico->value),
                TextInput::make('transportista_razon_social')->label('Empresa de transporte')->maxLength(250)->columnSpan(['md' => 2])
                    ->visible(fn (Get $get) => self::valor($get('modalidad')) === ModalidadTraslado::Publico->value)
                    ->required(fn (Get $get) => self::valor($get('modalidad')) === ModalidadTraslado::Publico->value),

                TextInput::make('vehiculo_placa')->label('Placa del vehículo')->maxLength(10)
                    ->visible(fn (Get $get) => self::valor($get('modalidad')) === ModalidadTraslado::Privado->value)
                    ->required(fn (Get $get) => self::valor($get('modalidad')) === ModalidadTraslado::Privado->value)
                    ->dehydrateStateUsing(fn (?string $state) => $state ? strtoupper(str_replace('-', '', $state)) : null),
                Select::make('conductor_tipo_documento')->label('Documento del conductor')->native(false)->default('1')
                    ->options([TipoDocumentoIdentidad::Dni->value => 'DNI', TipoDocumentoIdentidad::CarnetExtranjeria->value => 'Carnet de extranjería', TipoDocumentoIdentidad::Pasaporte->value => 'Pasaporte'])
                    ->visible(fn (Get $get) => self::valor($get('modalidad')) === ModalidadTraslado::Privado->value),
                TextInput::make('conductor_numero_documento')->label('Número de documento')->maxLength(15)
                    ->visible(fn (Get $get) => self::valor($get('modalidad')) === ModalidadTraslado::Privado->value)
                    ->required(fn (Get $get) => self::valor($get('modalidad')) === ModalidadTraslado::Privado->value),
                TextInput::make('conductor_nombres')->label('Nombres')->maxLength(100)
                    ->visible(fn (Get $get) => self::valor($get('modalidad')) === ModalidadTraslado::Privado->value)
                    ->required(fn (Get $get) => self::valor($get('modalidad')) === ModalidadTraslado::Privado->value),
                TextInput::make('conductor_apellidos')->label('Apellidos')->maxLength(100)
                    ->visible(fn (Get $get) => self::valor($get('modalidad')) === ModalidadTraslado::Privado->value)
                    ->required(fn (Get $get) => self::valor($get('modalidad')) === ModalidadTraslado::Privado->value),
                TextInput::make('conductor_licencia')->label('Licencia de conducir')->maxLength(20)
                    ->visible(fn (Get $get) => self::valor($get('modalidad')) === ModalidadTraslado::Privado->value)
                    ->required(fn (Get $get) => self::valor($get('modalidad')) === ModalidadTraslado::Privado->value),
            ]),

            Section::make('Puntos de partida y llegada')->columns(['default' => 1, 'md' => 4])->schema([
                $ubigeo('partida_ubigeo', 'Ubigeo de partida'),
                TextInput::make('partida_direccion')->label('Dirección de partida')->required()->maxLength(250)->columnSpan(['md' => 3]),
                $ubigeo('llegada_ubigeo', 'Ubigeo de llegada'),
                TextInput::make('llegada_direccion')->label('Dirección de llegada')->required()->maxLength(250)->columnSpan(['md' => 3]),
            ]),

            Section::make('Bienes a trasladar')->schema([
                Repeater::make('items')->label('Ítems')->hiddenLabel()->minItems(1)->required()
                    ->defaultItems(1)->addActionLabel('Agregar ítem')
                    ->columns(['default' => 2, 'md' => 6])
                    ->schema([
                        Select::make('producto_id')->label('Producto')->searchable()->native(false)->columnSpan(['md' => 2])
                            ->getSearchResultsUsing(fn (string $busqueda) => Producto::query()->where('empresa_id', Filament::getTenant()?->id)
                                ->where(fn ($q) => $q->where('descripcion', 'like', "%{$busqueda}%")->orWhere('codigo', 'like', "%{$busqueda}%"))
                                ->limit(20)->pluck('descripcion', 'id'))
                            ->getOptionLabelUsing(fn ($value) => Producto::find($value)?->descripcion)
                            ->live()
                            ->afterStateUpdated(function (Set $set, ?int $state) {
                                if ($p = $state ? Producto::query()->where('empresa_id', Filament::getTenant()?->id)->find($state) : null) {
                                    $set('codigo', $p->codigo);
                                    $set('descripcion', $p->descripcion);
                                    $set('unidad_medida', $p->unidad_medida);
                                }
                            }),
                        TextInput::make('codigo')->label('Código')->maxLength(50),
                        TextInput::make('descripcion')->label('Descripción')->required()->maxLength(250)->columnSpan(['md' => 2]),
                        Select::make('unidad_medida')->label('Unidad')->options(UnidadMedida::class)->default('NIU')->required()->native(false),
                        TextInput::make('cantidad')->label('Cantidad')->required()->numeric()->minValue(0.001)->step('0.001'),
                    ]),
            ]),
        ]);
    }
}
