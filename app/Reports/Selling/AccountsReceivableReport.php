<?php

namespace App\Reports\Selling;

/** Accounts Receivable, with aging (spec §6.1). */
class AccountsReceivableReport extends AgingReport
{
    public static function key(): string
    {
        return 'accounts-receivable';
    }

    public function label(): string
    {
        return __('Accounts Receivable');
    }

    public function description(): string
    {
        return __('What each customer owes, and how long it has been overdue.');
    }

    protected function receivable(): bool
    {
        return true;
    }
}
