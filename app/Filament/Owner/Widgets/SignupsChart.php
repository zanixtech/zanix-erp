<?php

namespace App\Filament\Owner\Widgets;

use App\Owner\OwnerDashboard;
use Filament\Widgets\ChartWidget;

/** New customers per month, the last 12 months (spec §8.2: signups). One series: the title names it. */
class SignupsChart extends ChartWidget
{
    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    protected ?string $maxHeight = '260px';

    public function getHeading(): ?string
    {
        return __('New customers per month');
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        $months = collect(app(OwnerDashboard::class)->signups());

        return [
            'datasets' => [[
                'label' => __('New customers'),
                'data' => $months->pluck('count')->all(),
                'backgroundColor' => '#3B6FB6', // a neutral blue: red would read as "bad"
                'borderRadius' => 4,
                'maxBarThickness' => 28,
            ]],
            'labels' => $months->map(fn (array $m) => $m['month']->format('M Y'))->all(),
        ];
    }

    protected function getOptions(): array
    {
        return [
            'plugins' => ['legend' => ['display' => false]],
            'scales' => ['y' => ['beginAtZero' => true, 'ticks' => ['precision' => 0], 'grid' => ['color' => 'rgba(127,127,127,.15)']], 'x' => ['grid' => ['display' => false]]],
        ];
    }
}
