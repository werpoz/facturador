<?php

namespace App\Filament\Backoffice\Widgets;

use App\Services\Plataforma\ResumenPlataforma;
use Filament\Widgets\ChartWidget;

class CobrosPorMes extends ChartWidget
{
    protected static ?int $sort = 3;

    protected ?string $heading = 'Cobros por mes';

    protected ?string $maxHeight = '240px';

    protected function getData(): array
    {
        $meses = app(ResumenPlataforma::class)->porMes();

        return [
            'labels' => $meses->pluck('mes')->all(),
            'datasets' => [['label' => 'S/', 'data' => $meses->pluck('cobrado')->all()]],
        ];
    }

    protected function getOptions(): array
    {
        return [
            'plugins' => ['legend' => ['display' => false]],
            'scales' => ['y' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]]],
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
