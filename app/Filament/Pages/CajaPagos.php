<?php

namespace App\Filament\Pages;

use App\Enums\MedioPago;
use App\Enums\Permiso;
use App\Filament\Resources\Compras\CompraResource;
use App\Filament\Resources\Ventas\VentaResource;
use App\Models\MovimientoCaja;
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
use UnitEnum;

/** Cash by user: a seller sees what they collected; admin and accountant see everyone and can pick one. */
class CajaPagos extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.table';

    protected static ?string $slug = 'caja/pagos';

    protected static string|BackedEnum|null $navigationIcon = null;

    protected static string|UnitEnum|null $navigationGroup = 'Caja';

    protected static ?string $navigationLabel = 'Pagos';

    protected static ?string $title = 'Caja: pagos';

    public static function canAccess(): bool
    {
        return Permisos::puede(Permiso::VerVentas);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => $this->movimientos())
            ->columns([
                TextColumn::make('fecha')->date('d/m/Y')->sortable(),
                TextColumn::make('tipo')->badge()
                    ->formatStateUsing(fn (string $state) => $state === MovimientoCaja::INGRESO ? 'Ingreso' : 'Egreso')
                    ->color(fn (string $state) => $state === MovimientoCaja::INGRESO ? 'success' : 'danger'),
                TextColumn::make('documento')->color('primary')->placeholder('-')
                    ->getStateUsing(fn (MovimientoCaja $record) => $record->venta?->codigo ?? $record->compra?->documento)
                    ->url(fn (MovimientoCaja $record) => match (true) {
                        $record->venta_id !== null => VentaResource::getUrl('view', ['record' => $record->venta_id]),
                        $record->compra_id !== null => CompraResource::getUrl('view', ['record' => $record->compra_id]),
                        default => null,
                    }),
                TextColumn::make('medio')->visibleFrom('md'),
                TextColumn::make('referencia')->label('N.° de operación')->placeholder('-')->visibleFrom('lg'),
                TextColumn::make('monto')->alignEnd()->weight('bold')
                    ->money(fn (MovimientoCaja $record) => $record->moneda, locale: 'es_PE'),
                TextColumn::make('user.name')->label('Usuario')->placeholder('Sistema')->visibleFrom('lg'),
                TextColumn::make('situacion')->label('Situación')->badge()
                    ->getStateUsing(fn (MovimientoCaja $record) => $record->anulado_at ? 'Anulado' : 'Vigente')
                    ->color(fn (string $state) => $state === 'Anulado' ? 'danger' : 'success'),
            ])
            ->defaultSort(fn (Builder $query) => $query->orderByDesc('fecha')->orderByDesc('id'))
            ->filters([
                Filter::make('fecha')
                    ->schema([
                        DatePicker::make('desde')->default(today()->toDateString()),
                        DatePicker::make('hasta')->default(today()->toDateString()),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['desde'] ?? null, fn ($q, $d) => $q->whereDate('fecha', '>=', $d))
                        ->when($data['hasta'] ?? null, fn ($q, $d) => $q->whereDate('fecha', '<=', $d))),
                SelectFilter::make('user_id')->label('Usuario')
                    ->options(fn () => Filament::getTenant()->users()->pluck('name', 'users.id'))
                    ->visible(fn () => Permisos::puede(Permiso::VerTotales)),
                SelectFilter::make('medio')->options(MedioPago::class),
                SelectFilter::make('tipo')->options([MovimientoCaja::INGRESO => 'Ingreso', MovimientoCaja::EGRESO => 'Egreso']),
            ]);
    }

    /** Totals of what the filters show, voided payments aside. Currencies are never added together. */
    public function getSubheading(): string
    {
        $vigentes = $this->getFilteredTableQuery()->whereNull('anulado_at')->get()->groupBy('moneda')->sortKeys();

        if ($vigentes->isEmpty()) {
            return 'Sin pagos en este periodo.';
        }

        return $vigentes->map(function ($movimientos, string $moneda) {
            $neto = fn ($lista) => (float) $lista->sum(fn (MovimientoCaja $m) => $m->tipo === MovimientoCaja::INGRESO ? $m->monto : -$m->monto);
            $suma = fn (string $tipo) => (float) $movimientos->where('tipo', $tipo)->sum('monto');

            return sprintf(
                '%s · Ingresos %s · Egresos %s · Saldo %s · En efectivo %s',
                $moneda,
                number_format($suma(MovimientoCaja::INGRESO), 2),
                number_format($suma(MovimientoCaja::EGRESO), 2),
                number_format($neto($movimientos), 2),
                number_format($neto($movimientos->where('medio', MedioPago::Efectivo)), 2),
            );
        })->join('  |  ');
    }

    private function movimientos(): Builder
    {
        return MovimientoCaja::deEmpresa(Filament::getTenant()->id)
            ->with(['venta', 'compra', 'user'])
            ->when(! Permisos::puede(Permiso::VerTotales), fn (Builder $q) => $q->where('user_id', auth()->id()))
            ->when(! Permisos::puede(Permiso::VerCompras), fn (Builder $q) => $q->where('tipo', MovimientoCaja::INGRESO));
    }
}
