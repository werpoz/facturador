<?php

namespace App\Filament\Backoffice\Widgets;

use App\Services\Plataforma\ResumenPlataforma;
use Filament\Widgets\ChartWidget;

class DocumentosPorMes extends ChartWidget
{
    protected static ?int $sort = 4;

    protected ?string $heading = 'Documentos emitidos por mes';

    protected ?string $maxHeight = '240px';

    protected function getData(): array
    {
        $meses = app(ResumenPlataforma::class)->porMes();

        return [
            'labels' => $meses->pluck('mes')->all(),
            'datasets' => [['label' => 'Documentos', 'data' => $meses->pluck('documentos')->all()]],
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
