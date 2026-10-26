<?php

namespace App\Filament\App\Widgets;

use App\Dashboard\HomeFigures;
use App\Filament\App\Pages\Documents\ListDocuments;
use App\Filament\App\Pages\ReportPage;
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
        $figures = HomeFigures::forCurrentUser();
        if ($figures?->company() === null) {
            return [];
        }
        $stats = [];

        if ($figures->can('sales_invoice')) {
            $now = $figures->sales(now()->startOfMonth()->toDateString(), now()->toDateString());
            $last = $figures->sales(now()->subMonthNoOverflow()->startOfMonth()->toDateString(), now()->subMonthNoOverflow()->toDateString());
            $change = bccomp($last, '0', 3) > 0 ? (int) round((float) bcdiv(bcmul(bcsub($now, $last, 3), '100', 3), $last, 3)) : null;
            $stats[] = Stat::make(__('Sales this month'), $figures->money($now))
                ->description($change === null ? __('Nothing sold by this day last month') : ($change >= 0 ? __(':percent% more than by this day last month', ['percent' => $change]) : __(':percent% less than by this day last month', ['percent' => -$change])))
                ->descriptionIcon($change === null ? null : ($change >= 0 ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down'))
                ->color($change === null ? 'gray' : ($change >= 0 ? 'success' : 'danger'))
                ->url(ListDocuments::getUrl(['doctype' => 'sales_invoice']));
        }
        if ($figures->can('sales_invoice')) {
            $stats[] = Stat::make(__('Customers owe you'), $figures->money($figures->outstanding('sales')))
                ->description(__('Unpaid sales invoices'))
                ->url($figures->canReport('accounts-receivable') ? ReportPage::getUrl(['report' => 'accounts-receivable']) : null);
        }
        if ($figures->can('purchase_invoice')) {
            $stats[] = Stat::make(__('You owe suppliers'), $figures->money($figures->outstanding('purchase')))
                ->description(__('Unpaid purchase invoices'))
                ->url($figures->canReport('accounts-payable') ? ReportPage::getUrl(['report' => 'accounts-payable']) : null);
        }
        if ($figures->canReport('balance-sheet')) {
            $stats[] = Stat::make(__('Cash and bank'), $figures->money($figures->cashAndBank()))
                ->description(__('In cash and bank accounts today'))
                ->url(ReportPage::getUrl(['report' => 'balance-sheet']));
        }

        return $stats;
    }

    protected function getHeading(): ?string
    {
        return HomeFigures::forCurrentUser()?->company()?->name;
    }
}
