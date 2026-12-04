<?php

namespace App\Filament\Resources\Compras\Pages;

use App\Enums\EstadoCompra;
use App\Filament\Resources\Compras\CompraResource;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListCompras extends ListRecords
{
    protected static string $resource = CompraResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Registrar compra'),
        ];
    }

    /** Cuentas por pagar de un vistazo: cuánto se debe y cuánto ya venció */
    public function getSubheading(): ?string
    {
        $porPagar = (string) $this->conSaldo()->sum('saldo'); // texto: BigDecimal recorta los float
        $vencido = (string) $this->conSaldo()->whereDate('fecha_vencimiento', '<', today())->sum('saldo');

        $texto = 'Por pagar a proveedores: S/ '.$this->monto($porPagar);

        return BigDecimal::of($vencido)->isPositive() ? $texto.' · vencido: S/ '.$this->monto($vencido) : $texto;
    }

    public function getTabs(): array
    {
        return [
            'todas' => Tab::make('Todas'),
            'por_pagar' => Tab::make('Por pagar')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('estado', EstadoCompra::conSaldo())),
            'vencidas' => Tab::make('Vencidas')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('estado', EstadoCompra::conSaldo())
                    ->whereDate('fecha_vencimiento', '<', today()))
                ->badge(fn () => $this->conSaldo()->whereDate('fecha_vencimiento', '<', today())->count() ?: null)
                ->badgeColor('danger'),
        ];
    }

    private function conSaldo(): Builder
    {
        return CompraResource::getModel()::query()
            ->where('empresa_id', Filament::getTenant()?->id)
            ->whereIn('estado', EstadoCompra::conSaldo());
    }

    private function monto(mixed $valor): string
    {
        return number_format((float) (string) BigDecimal::of($valor ?: '0')->toScale(2, RoundingMode::HalfUp), 2, '.', ',');
    }
}
