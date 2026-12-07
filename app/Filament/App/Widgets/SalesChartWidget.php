<?php

namespace App\Filament\App\Widgets;

use App\Dashboard\DashboardWidgets;
use App\Dashboard\HomeFigures;
use App\Models\User;
use Filament\Widgets\ChartWidget;

/** Sales per month for the last 12 months, for roles that may read sales invoices (spec §4.13). */
class SalesChartWidget extends ChartWidget
{
    protected static ?int $sort = -2;

    protected ?string $pollingInterval = null;

    protected ?string $maxHeight = '260px';

    public static function dashboardLabel(): string
    {
        return __('Sales per month');
    }

    public static function canView(): bool
    {
        $user = auth()->user();

        return $user instanceof User && (new DashboardWidgets($user))->salesChart() !== null;
    }

    public function getHeading(): string
    {
        return __('Sales per month');
    }

    public function getDescription(): ?string
    {
        $currency = HomeFigures::forCurrentUser()?->company()?->defaultCurrency?->code;

        return $currency ? __('Submitted sales invoices, less returns, in :currency.', ['currency' => $currency]) : null;
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        $sales = HomeFigures::forCurrentUser()?->monthlySales() ?? [];

        return [
            'datasets' => [[
                'label' => __('Sales'),
                'data' => array_map(fn (string $total) => round((float) $total, 2), array_values($sales)),
                'backgroundColor' => '#C8102E', // Zanix Red, the panel's primary
                'borderWidth' => 0,
                'borderRadius' => 4,
                'maxBarThickness' => 32,
            ]],
            'labels' => array_map(HomeFigures::monthLabel(...), array_keys($sales)),
        ];
    }

    protected function getOptions(): array
    {
        return [
            'plugins' => ['legend' => ['display' => false]],
            'scales' => ['y' => ['beginAtZero' => true, 'grid' => ['color' => 'rgba(128, 128, 128, 0.15)']], 'x' => ['grid' => ['display' => false]]],
        ];
    }
}
