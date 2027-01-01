<?php

namespace App\Filament\Resources\Proveedores;

use Filament\Schemas\Components\Utilities\Set;
use App\Filament\Concerns\BuscarDocumento;
use App\Enums\Permiso;
use App\Enums\TipoDocumentoIdentidad;
use App\Filament\Concerns\AutorizaBorrado;
use App\Filament\Concerns\EtiquetasEnEspanol;
use App\Filament\Resources\Proveedores\Pages\ManageProveedores;
use App\Models\Proveedor;
use App\Support\Permisos;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

class ProveedorResource extends Resource
{
    use AutorizaBorrado;
    use EtiquetasEnEspanol;

    protected static ?string $model = Proveedor::class;

    protected static string|BackedEnum|null $navigationIcon = null;

    protected static string|UnitEnum|null $navigationGroup = 'Compras';

    protected static ?int $navigationSort = 3;

    protected static ?string $modelLabel = 'proveedor';

    protected static ?string $pluralModelLabel = 'proveedores';

    protected static ?string $slug = 'proveedores';

    protected static ?string $tenantRelationshipName = 'proveedores';

    protected static ?string $recordTitleAttribute = 'razon_social';

    /** Campos reutilizables (también los usa el "nuevo proveedor" rápido del formulario de compra) */
    public static function campos(): array
    {
        return [
            Select::make('tipo_documento')
                ->label('Tipo de documento')
                ->options(TipoDocumentoIdentidad::class)
                ->default(TipoDocumentoIdentidad::Ruc)
                ->required()
                ->live(),
            TextInput::make('numero_documento')
                ->label('Número de documento')
                ->suffixAction(BuscarDocumento::accion('numero_documento', fn (Get $get) => self::tipo($get), function (Set $set, array $datos) {
                    $set('razon_social', $datos['nombre']);
                    if ($datos['direccion_completa']) {
                        $set('direccion', $datos['direccion_completa']);
                    }
                }))
                ->required()
                ->maxLength(15)
                ->length(fn (Get $get) => self::tipo($get)?->longitud())
                // Not numeric(): a number input drops the leading zero of a DNI
                ->inputMode(fn (Get $get) => self::tipo($get)?->longitud() ? 'numeric' : 'text')
                ->rules(fn (Get $get) => self::tipo($get)?->longitud() ? ['regex:/^\d+$/'] : [])
                ->unique(
                    table: Proveedor::class,
                    ignoreRecord: true,
                    modifyRuleUsing: fn (Unique $rule, Get $get) => $rule
                        ->where('empresa_id', Filament::getTenant()?->id)
                        ->where('tipo_documento', self::tipo($get)?->value),
                ),
            TextInput::make('razon_social')
                ->label(fn (Get $get) => self::tipo($get) === TipoDocumentoIdentidad::Ruc ? 'Razón social' : 'Nombre completo')
                ->required()
                ->maxLength(255)
                ->columnSpanFull(),
            TextInput::make('direccion')->label('Dirección')->maxLength(255)->columnSpanFull(),
            TextInput::make('email')->label('Correo')->email(),
            TextInput::make('telefono')->label('Teléfono')->tel()->maxLength(30),
        ];
    }

    private static function tipo(Get $get): ?TipoDocumentoIdentidad
    {
        $v = $get('tipo_documento');

        return $v instanceof TipoDocumentoIdentidad ? $v : TipoDocumentoIdentidad::tryFrom((string) $v);
    }

    public static function canViewAny(): bool
    {
        return Permisos::puede(Permiso::VerCompras);
    }

    public static function canCreate(): bool
    {
        return Permisos::puede(Permiso::GestionarCompras);
    }

    public static function canEdit(Model $record): bool
    {
        return Permisos::puede(Permiso::GestionarCompras);
    }

    public static function canDelete(Model $record): bool
    {
        return Permisos::puede(Permiso::GestionarCompras);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components(self::campos());
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->withCount('compras'))
            ->columns([
                TextColumn::make('tipo_documento')->label('Tipo')->badge()->visibleFrom('md'),
                TextColumn::make('resumen')->label('Proveedor')->hiddenFrom('md')->wrap()
                    ->getStateUsing(fn (Proveedor $record) => $record->razon_social)
                    ->description(fn (Proveedor $record) => $record->tipo_documento->getLabel().' '.$record->numero_documento),
                TextColumn::make('numero_documento')->label('Documento')->searchable()->copyable()->visibleFrom('md'),
                TextColumn::make('razon_social')->label('Nombre / Razón social')->searchable()->wrap()->visibleFrom('md'),
                TextColumn::make('telefono')->label('Teléfono')->toggleable()->visibleFrom('lg'),
                TextColumn::make('email')->label('Correo')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                EditAction::make(),
                // Un proveedor con compras no se puede borrar: son registros contables
                DeleteAction::make()->hidden(fn (Proveedor $record) => $record->compras_count > 0),
            ])
            ->defaultSort('razon_social');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageProveedores::route('/'),
        ];
    }
}
