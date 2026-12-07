<?php

namespace App\Filament\App\Widgets;

use App\Dashboard\DashboardWidgets;
use App\Dashboard\HomeFigures;
use App\Models\User;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Sales this month, what customers owe, what is owed to suppliers, and cash and bank (spec §4.13), each only for roles that may read it. */
class BusinessOverviewWidget extends StatsOverviewWidget
{
    protected static ?int $sort = -3;

    protected ?string $pollingInterval = null;

    public static function dashboardLabel(): string
    {
        return __('Business at a glance');
    }

    public static function canView(): bool
    {
        return (new static)->getStats() !== [];
    }

    protected function getStats(): array
    {
        $user = auth()->user();
        $data = $user instanceof User ? (new DashboardWidgets($user))->businessOverview() : null;

        return array_map(fn (array $stat) => Stat::make($stat['label'], $stat['value'])
            ->description($stat['description'])
            ->descriptionIcon(match ($stat['trend']) {
                'up' => 'heroicon-m-arrow-trending-up', 'down' => 'heroicon-m-arrow-trending-down', default => null
            })
            ->color($stat['color'])
            ->url($stat['url']), $data['stats'] ?? []);
    }

    protected function getHeading(): ?string
    {
        return HomeFigures::forCurrentUser()?->company()?->name;
    }
}
