<?php

namespace App\Filament\Resources\Plataforma;

use App\Filament\Concerns\EtiquetasEnEspanol;
use App\Filament\Concerns\SoloPlataforma;
use App\Filament\Resources\Plataforma\Pages\ManagePlanes;
use App\Models\Plan;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class PlanResource extends Resource
{
    use EtiquetasEnEspanol, SoloPlataforma;

    protected static ?string $model = Plan::class;

    protected static ?string $slug = 'plataforma/planes';

    protected static bool $isScopedToTenant = false;

    protected static string|UnitEnum|null $navigationGroup = 'Plataforma';

    protected static ?string $navigationLabel = 'Planes';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'plan';

    protected static ?string $pluralModelLabel = 'planes';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('nombre')->required()->maxLength(60)->unique(ignoreRecord: true)->columnSpanFull(),
            TextInput::make('precio')->label('Precio mensual (S/)')->numeric()->minValue(0)->required(),
            TextInput::make('precio_excedente')->label('Precio por documento extra (S/)')->numeric()->minValue(0)->default(0)->required(),
            TextInput::make('limite_documentos')->label('Documentos por mes')->integer()->minValue(0)->placeholder('Sin tope'),
            TextInput::make('limite_usuarios')->label('Usuarios')->integer()->minValue(1)->placeholder('Sin tope'),
            Toggle::make('activo')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nombre')->weight('bold'),
                TextColumn::make('precio')->money('PEN'),
                TextColumn::make('limite_documentos')->label('Documentos')->placeholder('Sin tope'),
                TextColumn::make('limite_usuarios')->label('Usuarios')->placeholder('Sin tope'),
                IconColumn::make('activo')->boolean(),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManagePlanes::route('/')];
    }
}
