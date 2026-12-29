<?php

namespace App\Filament\Backoffice\Resources;

use App\Filament\Backoffice\Resources\Pages\ManageDetraccionCodigos;
use App\Filament\Concerns\EtiquetasEnEspanol;
use App\Filament\Concerns\SoloPlataforma;
use App\Models\DetraccionCodigo;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class DetraccionCodigoResource extends Resource
{
    use EtiquetasEnEspanol, SoloPlataforma;

    protected static ?string $model = DetraccionCodigo::class;

    protected static ?string $slug = 'detracciones';

    protected static ?string $navigationLabel = 'Detracciones';

    protected static ?int $navigationSort = 3;

    protected static ?string $modelLabel = 'código de detracción';

    protected static ?string $pluralModelLabel = 'códigos de detracción';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('codigo')->label('Código (catálogo 54)')->required()->length(3)->numeric()->unique(ignoreRecord: true),
            TextInput::make('porcentaje')->label('Porcentaje')->numeric()->minValue(0.001)->maxValue(100)->suffix('%')->required(),
            TextInput::make('descripcion')->label('Descripción')->required()->maxLength(255)->columnSpanFull(),
            Toggle::make('activo')->default(true),
        ]);
    }

    // Codes are deactivated, never deleted: products and issued documents refer to them
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('codigo')->label('Código')->weight('bold'),
                TextColumn::make('descripcion')->label('Descripción')->wrap(),
                TextColumn::make('porcentaje')->label('%')->formatStateUsing(fn ($state) => (float) $state),
                IconColumn::make('activo')->boolean(),
            ])
            ->defaultSort('codigo')
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageDetraccionCodigos::route('/')];
    }
}
