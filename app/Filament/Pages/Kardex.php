<?php

namespace App\Filament\Pages;

use App\Enums\Permiso;
use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Services\Inventario\StockService;
use App\Support\Permisos;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;
use UnitEnum;

/** One product over a period: opening balance, what came in, what went out and closing balance. */
class Kardex extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.table';

    /** Bound to the URL so a product list link opens the kardex of that product. */
    #[Url(as: 'filters')]
    public ?array $tableFilters = null;

    protected static ?string $slug = 'kardex';

    protected static string|BackedEnum|null $navigationIcon = null;

    protected static string|UnitEnum|null $navigationGroup = 'Inventario';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Kardex';

    public static function canAccess(): bool
    {
        return Permisos::puede(Permiso::VerProductos);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => MovimientoStock::query()
                ->where('empresa_id', Filament::getTenant()->id)
                ->with(['comprobante', 'compra']))
            ->columns([
                TextColumn::make('created_at')->label('Fecha')->dateTime('d/m/Y H:i'),
                TextColumn::make('tipo')->badge(),
                TextColumn::make('documento')->placeholder('-')->wrap()->visibleFrom('md')
                    ->getStateUsing(fn (MovimientoStock $record) => $record->comprobante?->numero
                        ?? $record->compra?->documento ?? $record->motivo),
                TextColumn::make('entrada')->alignEnd()->color('success')->placeholder('-')
                    ->getStateUsing(fn (MovimientoStock $record) => (float) $record->cantidad > 0 ? StockService::fmt($record->cantidad) : null),
                TextColumn::make('salida')->alignEnd()->color('danger')->placeholder('-')
                    ->getStateUsing(fn (MovimientoStock $record) => (float) $record->cantidad < 0 ? StockService::fmt(abs((float) $record->cantidad)) : null),
                TextColumn::make('stock_resultante')->label('Saldo')->alignEnd()->weight('bold')
                    ->formatStateUsing(fn ($state) => StockService::fmt($state)),
            ])
            ->defaultSort('id')
            ->paginated(false)
            ->emptyStateHeading('Sin movimientos en este periodo')
            ->filters([
                SelectFilter::make('producto_id')->label('Producto')->searchable()->selectablePlaceholder(false)
                    ->default(fn () => $this->productos()->value('id'))
                    ->options(fn () => $this->productos()->pluck('descripcion', 'id')),
                Filter::make('fecha')
                    ->schema([
                        DatePicker::make('desde')->default(today()->startOfMonth()->toDateString()),
                        DatePicker::make('hasta')->default(today()->toDateString()),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['desde'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
                        ->when($data['hasta'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))),
            ]);
    }

    public function getSubheading(): string
    {
        $producto = $this->productos()->find($this->getTableFilterState('producto_id')['value'] ?? null);

        if (! $producto) {
            return 'Elige un producto que controle stock.';
        }

        $rango = $this->getTableFilterState('fecha') ?? [];
        // The balance each movement left behind is the source of truth: nothing is recomputed here
        $antes = filled($rango['desde'] ?? null)
            ? MovimientoStock::query()->where('producto_id', $producto->id)
                ->whereDate('created_at', '<', $rango['desde'])->latest('id')->value('stock_resultante')
            : 0;
        $lineas = $this->getFilteredTableQuery()->get();
        $inicial = (float) $antes;
        $entradas = (float) $lineas->sum(fn (MovimientoStock $m) => max((float) $m->cantidad, 0));
        $salidas = (float) $lineas->sum(fn (MovimientoStock $m) => max(-(float) $m->cantidad, 0));

        return sprintf(
            '%s · Saldo inicial %s · Entradas %s · Salidas %s · Saldo final %s',
            $producto->descripcion,
            StockService::fmt($inicial),
            StockService::fmt($entradas),
            StockService::fmt($salidas),
            StockService::fmt($inicial + $entradas - $salidas),
        );
    }

    private function productos(): Builder
    {
        return Producto::query()
            ->where('empresa_id', Filament::getTenant()->id)
            ->where('controla_stock', true)
            ->orderBy('descripcion');
    }
}
