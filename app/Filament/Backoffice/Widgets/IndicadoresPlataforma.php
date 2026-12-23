<?php

namespace App\Filament\Backoffice\Widgets;

use App\Services\Plataforma\ResumenPlataforma;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class IndicadoresPlataforma extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected function getStats(): array
    {
        $t = app(ResumenPlataforma::class)->totales();

        return [
            Stat::make('Cobrado este mes', 'S/ '.number_format($t['cobrado_mes'], 2)),
            Stat::make('Excedente del periodo anterior', 'S/ '.number_format($t['excedente'], 2)),
            Stat::make('Clientes activos', $t['activas'])->description("{$t['por_vencer']} por vencer"),
            Stat::make('En solo lectura', $t['solo_lectura'])->color($t['solo_lectura'] ? 'danger' : 'gray'),
        ];
    }
}
