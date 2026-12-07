<?php

namespace App\Filament\App\Widgets;

use App\Dashboard\DashboardWidgets;
use App\Models\User;
use Filament\Widgets\Widget;

/** "Today's USD rate isn't entered; 1,470 from yesterday is being used" (spec §6.1). */
class MissingRatesWidget extends Widget
{
    protected string $view = 'filament.app.widgets.missing-rates';

    protected static ?int $sort = -5;

    protected int|string|array $columnSpan = 'full';

    public static function dashboardLabel(): string
    {
        return __('Missing exchange rates');
    }

    public static function canView(): bool
    {
        // Only shown when something is missing, so the dashboard has no empty box.
        return (new static)->reminders() !== [];
    }

    /** @return list<array{company: string, from: string, to: string, rate: ?string, date: ?string, text: string, url: string}> */
    public function reminders(): array
    {
        $user = auth()->user();

        return $user instanceof User ? (new DashboardWidgets($user))->missingRates() : [];
    }
}
