<?php

namespace App\Filament\App\Widgets;

use App\Dashboard\DashboardWidgets;
use App\Models\User;
use App\Reports\ReportUrls;
use Filament\Widgets\Widget;

/** Batches with stock that expire within 30 days, or already have (spec §6.2: batches with expiry dates). */
class ExpiringBatchesWidget extends Widget
{
    public const DAYS = 30;

    protected string $view = 'filament.app.widgets.expiring-batches';

    protected static ?int $sort = -4;

    protected int|string|array $columnSpan = 'full';

    public static function dashboardLabel(): string
    {
        return __('Batches expiring soon');
    }

    public static function canView(): bool
    {
        return (new static)->batches() !== [];
    }

    /** @return list<array{batch_no: string, expiry_date: string, expired: bool, text: string}> */
    public function batches(): array
    {
        $user = auth()->user();

        return $user instanceof User ? (new DashboardWidgets($user))->expiringBatches() : [];
    }

    public function reportUrl(): string
    {
        return ReportUrls::show('batch-balance');
    }
}
