<?php

namespace App\Filament\Resources\GuiasRemision;

use App\Enums\EstadoComprobante;
use App\Enums\MotivoTraslado;
use App\Enums\Permiso;
use App\Filament\Concerns\EtiquetasEnEspanol;
use App\Filament\Resources\GuiasRemision\Pages\CreateGuiaRemision;
use App\Filament\Resources\GuiasRemision\Pages\ListGuiasRemision;
use App\Filament\Resources\GuiasRemision\Pages\ViewGuiaRemision;
use App\Filament\Resources\GuiasRemision\Schemas\GuiaRemisionForm;
use App\Filament\Resources\GuiasRemision\Schemas\GuiaRemisionInfolist;
use App\Models\GuiaRemision;
use App\Support\Permisos;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class GuiaRemisionResource extends Resource
{
    use EtiquetasEnEspanol;

    protected static ?string $model = GuiaRemision::class;

    protected static string|BackedEnum|null $navigationIcon = null;

    protected static string|UnitEnum|null $navigationGroup = 'Inventario';

    protected static ?string $navigationLabel = 'Guías de remisión';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'guía de remisión';

    protected static ?string $pluralModelLabel = 'guías de remisión';

    public static function canViewAny(): bool
    {
        return Permisos::puede(Permiso::VerVentas);
    }

    public static function canCreate(): bool
    {
        return Permisos::puede(Permiso::EmitirVentas);
    }

    /** Una guía emitida es inmutable: se corrige emitiendo otra. */
    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return GuiaRemisionForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return GuiaRemisionInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('fecha_emision')->label('Emisión')->date('d/m/Y')->sortable(),
                TextColumn::make('numero')->label('Número')->weight('bold')
                    ->searchable(['serie', 'correlativo'])
                    ->description(fn (GuiaRemision $record) => $record->motivo->getLabel()),
                TextColumn::make('destinatario_razon_social')->label('Destinatario')->wrap()->searchable(),
                TextColumn::make('llegada_direccion')->label('Destino')->limit(40)->visibleFrom('md'),
                TextColumn::make('fecha_inicio_traslado')->label('Traslado')->date('d/m/Y')->visibleFrom('md'),
                TextColumn::make('estado')->badge(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('estado')->options(EstadoComprobante::class)->multiple(),
                SelectFilter::make('motivo')->options(MotivoTraslado::class),
            ])
            ->recordActions([ViewAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListGuiasRemision::route('/'),
            'create' => CreateGuiaRemision::route('/create'),
            'view' => ViewGuiaRemision::route('/{record}'),
        ];
    }
}
