<?php

namespace App\Filament\Pages\Tenancy;

use Filament\Schemas\Components\Utilities\Set;
use App\Filament\Concerns\BuscarDocumento;
use App\Enums\TipoDocumentoIdentidad;
use App\Enums\RegimenTributario;
use App\Models\Empresa;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;

class CamposEmpresa
{
    public static function datos(): Section
    {
        return Section::make('Datos fiscales')
            ->description('Aparecen en tus comprobantes tal como los escribas aquí.')
            ->columns(['default' => 1, 'md' => 2, 'xl' => 4])
            ->schema([
                ...self::identificacion(),
                ...self::contacto(),
                ...self::operacion(),
            ]);
    }

    /** Who the company is: the minimum to register it. */
    public static function identificacion(): array
    {
        return [
            TextInput::make('ruc')
                ->label('RUC')
                ->suffixAction(BuscarDocumento::accion('ruc', fn () => TipoDocumentoIdentidad::Ruc, function (Set $set, array $datos) {
                    $set('razon_social', $datos['nombre']);
                    foreach (['direccion', 'ubigeo', 'departamento', 'provincia', 'distrito'] as $campo) {
                        if ($datos[$campo]) {
                            $set($campo, $datos[$campo]);
                        }
                    }
                }))
                ->required()
                ->length(11)
                ->numeric()
                ->disabled(fn (?Empresa $record) => (bool) $record?->tieneDocumentosEmitidos())
                ->helperText(fn (?Empresa $record) => $record?->tieneDocumentosEmitidos() ? 'No se puede cambiar: ya hay documentos emitidos.' : null)
                ->rule('regex:/^(10|15|16|17|20)\d{9}$/')
                ->validationMessages(['regex' => 'El RUC debe empezar con 10, 15, 16, 17 o 20.'])
                ->unique(Empresa::class, 'ruc', ignoreRecord: true),
            TextInput::make('razon_social')->label('Razón social')->required()->maxLength(255)->columnSpan(['xl' => 3]),
            Select::make('regimen_tributario')
                ->label('Régimen tributario')
                ->options(RegimenTributario::class)
                ->default(RegimenTributario::Mype)
                ->required()
                ->helperText('Si no lo sabes, consúltalo en tu ficha RUC. En el Nuevo RUS solo se emiten boletas.')
                ->columnSpan(['md' => 2]),
            TextInput::make('nombre_comercial')->label('Nombre comercial')->maxLength(255)->columnSpan(['md' => 2]),
        ];
    }

    /** Where it is and how to reach it. */
    public static function contacto(): array
    {
        return [
            TextInput::make('direccion')->label('Dirección fiscal')->maxLength(255)->columnSpanFull(),
            TextInput::make('ubigeo')->label('Ubigeo')->length(6)->inputMode('numeric')->regex('/^\d+$/')->placeholder('150101'),
            TextInput::make('departamento'),
            TextInput::make('provincia'),
            TextInput::make('distrito'),
            TextInput::make('telefono')->label('Teléfono')->tel(),
            TextInput::make('email')->label('Correo')->email(),
        ];
    }

    /** Preferences that can wait until the company is working. */
    public static function operacion(): array
    {
        return [
            TextInput::make('cuenta_detraccion')
                ->label('Cuenta de detracciones (Banco de la Nación)')
                ->maxLength(30)
                ->regex('/^[0-9-]+$/')
                ->helperText('Sin ella no se pueden emitir facturas con detracción.')
                ->columnSpan(['md' => 2]),
            Toggle::make('bloquear_venta_sin_stock')
                ->label('No permitir vender sin stock')
                ->helperText('Apagado: se puede vender aunque el sistema marque cero (el stock queda en negativo y te avisa). Encendido: la venta se bloquea.')
                ->columnSpanFull(),
            Toggle::make('reservar_stock_pedidos')
                ->label('Reservar stock en pedidos')
                ->helperText('Apagado: un pedido no toca el stock. Encendido: aparta las cantidades hasta que se facture o se anule. Vale para los pedidos nuevos.')
                ->columnSpanFull(),
            FileUpload::make('logo')->image()->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])->disk('public')->directory('logos')->maxSize(1024)->columnSpanFull(),
        ];
    }

    public static function pse(): Section
    {
        return Section::make('Conexión con el PSE')
            ->description('Usa "Simulado" para probar el sistema sin enviar nada a SUNAT.')
            ->columns(2)
            ->schema([
                Select::make('pse_proveedor')
                    ->label('Proveedor')
                    ->options(fn () => array_filter([
                        'fake' => config('facturacion.permitir_simulador') ? 'Simulado (pruebas, sin valor tributario)' : null,
                        'gior' => 'Gior Technology',
                    ]))
                    ->default(fn () => config('facturacion.permitir_simulador') ? 'fake' : 'gior')
                    ->required()
                    ->live(),
                Select::make('pse_entorno')
                    ->label('Entorno')
                    ->options(['beta' => 'Demo (pruebas)', 'produccion' => 'Producción'])
                    ->default('beta')
                    ->required()
                    ->rule(fn ($get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                        if ($value === 'produccion' && $get('pse_proveedor') === 'fake') {
                            $fail('El proveedor simulado no puede usarse en producción: elige un PSE real.');
                        }
                    }),
                // Gior entrega a cada cuenta un usuario y una contraseña (no un token fijo)
                TextInput::make('pse_usuario')
                    ->label('Usuario de Gior')
                    ->placeholder('USER20…')
                    ->maxLength(100)
                    ->visible(fn ($get) => $get('pse_proveedor') === 'gior')
                    ->required(fn ($get) => $get('pse_proveedor') === 'gior'),
                TextInput::make('pse_password')
                    ->label('Contraseña de Gior')
                    ->password()
                    ->revealable()
                    ->maxLength(255)
                    ->visible(fn ($get) => $get('pse_proveedor') === 'gior')
                    ->dehydrated(fn (?string $state) => filled($state)) // vacío = conservar la actual
                    ->required(fn ($get, ?Empresa $record) => $get('pse_proveedor') === 'gior' && blank($record?->pse_password))
                    ->helperText('Se guarda cifrada. Déjala vacía para mantener la actual.'),
            ]);
    }
}
