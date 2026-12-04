<?php

namespace App\Filament\Resources\Compras;

use App\Enums\EstadoCompra;
use App\Enums\FormaPagoCompra;
use App\Enums\Permiso;
use App\Filament\Concerns\AutorizaBorrado;
use App\Filament\Concerns\EtiquetasEnEspanol;
use App\Filament\Resources\Compras\Pages\CreateCompra;
use App\Filament\Resources\Compras\Pages\ListCompras;
use App\Filament\Resources\Compras\Pages\ViewCompra;
use App\Filament\Resources\Compras\Schemas\CompraForm;
use App\Filament\Resources\Compras\Schemas\CompraInfolist;
use App\Models\Compra;
use App\Support\Permisos;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class CompraResource extends Resource
{
    use AutorizaBorrado;
    use EtiquetasEnEspanol;

    protected static ?string $model = Compra::class;

    protected static string|BackedEnum|null $navigationIcon = null;

    protected static string|UnitEnum|null $navigationGroup = 'Compras';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'compra';

    protected static ?string $pluralModelLabel = 'compras';

    protected static ?string $recordTitleAttribute = 'documento';

    public static function canViewAny(): bool
    {
        return Permisos::puede(Permiso::VerCompras);
    }

    public static function canCreate(): bool
    {
        return Permisos::puede(Permiso::GestionarCompras);
    }

    /** Una compra registrada no se edita ni se borra: se anula desde su detalle */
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
        return CompraForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return CompraInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('proveedor'))
            ->columns([
                TextColumn::make('fecha_emision')->label('Fecha')->date('d/m/Y')->sortable(),
                TextColumn::make('documento')->label('Documento')->weight('bold')
                    ->description(fn (Compra $record) => $record->tipo_documento->getLabel())
                    ->searchable(['serie', 'numero']),
                TextColumn::make('proveedor.razon_social')->label('Proveedor')->wrap()->searchable(),
                TextColumn::make('forma_pago')->label('Pago')->badge()->color('gray')->visibleFrom('md'),
                TextColumn::make('fecha_vencimiento')->label('Vence')->date('d/m/Y')->placeholder('-')->sortable()
                    ->color(fn (Compra $record) => $record->estaVencida() ? 'danger' : null)
                    ->description(fn (Compra $record) => $record->estaVencida() ? 'Vencida' : null)
                    ->visibleFrom('md'),
                TextColumn::make('total')->money('PEN', locale: 'es_PE')->alignEnd()->sortable(),
                TextColumn::make('saldo')->label('Por pagar')->money('PEN', locale: 'es_PE')->alignEnd()->sortable()
                    ->color(fn (Compra $record) => $record->saldo > 0 ? 'warning' : 'gray'),
                TextColumn::make('estado')->badge(),
            ])
            ->defaultSort('fecha_emision', 'desc')
            ->filters([
                SelectFilter::make('proveedor_id')->label('Proveedor')
                    ->relationship('proveedor', 'razon_social', fn (Builder $q) => $q->where('empresa_id', Filament::getTenant()?->id))
                    ->searchable()->preload(),
                SelectFilter::make('estado')->options(EstadoCompra::class)->multiple(),
                SelectFilter::make('forma_pago')->label('Forma de pago')->options(FormaPagoCompra::class),
                Filter::make('fecha')
                    ->schema([DatePicker::make('desde'), DatePicker::make('hasta')])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['desde'] ?? null, fn ($q, $d) => $q->whereDate('fecha_emision', '>=', $d))
                        ->when($data['hasta'] ?? null, fn ($q, $d) => $q->whereDate('fecha_emision', '<=', $d))),
            ])
            ->recordActions([ViewAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCompras::route('/'),
            'create' => CreateCompra::route('/create'),
            'view' => ViewCompra::route('/{record}'),
        ];
    }
}
