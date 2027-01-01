<?php

namespace App\Filament\Resources\Sucursales;

use App\Enums\Permiso;
use App\Filament\Concerns\AutorizaBorrado;
use App\Filament\Concerns\EtiquetasEnEspanol;
use App\Filament\Resources\Sucursales\Pages\ManageSucursales;
use App\Models\Sucursal;
use App\Support\Permisos;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

class SucursalResource extends Resource
{
    use AutorizaBorrado;
    use EtiquetasEnEspanol;

    protected static ?string $model = Sucursal::class;

    protected static string|BackedEnum|null $navigationIcon = null;

    protected static ?string $navigationLabel = 'Sucursales';

    protected static string|UnitEnum|null $navigationGroup = 'Configuración';

    protected static ?string $modelLabel = 'sucursal';

    protected static ?string $recordTitleAttribute = 'nombre';

    public static function canViewAny(): bool
    {
        return Permisos::puedePorRol(Permiso::GestionarSeries);
    }

    public static function canCreate(): bool
    {
        return Permisos::puede(Permiso::GestionarSeries);
    }

    public static function canEdit(Model $record): bool
    {
        return Permisos::puede(Permiso::GestionarSeries);
    }

    public static function canDelete(Model $record): bool
    {
        return Permisos::puede(Permiso::GestionarSeries);
    }

    public static function form(Schema $schema): Schema
    {
        // La 0000 es el domicilio fiscal: su dirección es la de la empresa y se edita en "Datos de la empresa"
        $esPrincipal = fn (?Sucursal $record) => $record?->codigo_establecimiento === '0000';

        return $schema->columns(2)->components([
            TextInput::make('nombre')->required()->maxLength(100)->placeholder('Taller'),
            TextInput::make('codigo_establecimiento')
                ->label('Código de establecimiento')
                ->required()
                ->length(4)
                ->regex('/^\d{4}$/')
                ->default('0000')
                ->disabled($esPrincipal)
                ->helperText('El que SUNAT asigna a este local (0000 es el domicilio fiscal). Si no está registrado ante SUNAT, usa el 0000: SUNAT solo acepta direcciones registradas.')
                ->unique(
                    table: Sucursal::class,
                    ignoreRecord: true,
                    modifyRuleUsing: fn (Unique $rule) => $rule->where('empresa_id', Filament::getTenant()?->id),
                ),
            TextInput::make('direccion')->label('Dirección')->maxLength(255)->columnSpanFull()
                ->disabled($esPrincipal),
            TextInput::make('ubigeo')->label('Ubigeo')->length(6)->inputMode('numeric')->regex('/^\d+$/')->placeholder('150101')
                ->disabled($esPrincipal),
            TextInput::make('departamento')
                ->disabled($esPrincipal),
            TextInput::make('provincia')
                ->disabled($esPrincipal),
            TextInput::make('distrito')
                ->disabled($esPrincipal),
            Toggle::make('activo')->default(true)->inline(false)
                ->helperText(fn (?Sucursal $record) => $esPrincipal($record) ? 'Domicilio fiscal: sus datos se editan en la configuración de la empresa.' : null),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nombre')->weight('bold')->searchable()
                    ->description(fn (Sucursal $record) => $record->direccion),
                TextColumn::make('codigo_establecimiento')->label('Establecimiento'),
                TextColumn::make('series_count')->label('Series')->counts('series'),
                IconColumn::make('activo')->boolean()->label('Activa'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()->hidden(fn (Sucursal $record) => $record->series()->exists()),
            ])
            ->defaultSort('codigo_establecimiento');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageSucursales::route('/'),
        ];
    }
}
