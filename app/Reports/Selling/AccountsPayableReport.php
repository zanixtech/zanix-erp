<?php

namespace App\Reports\Selling;

/** Accounts Payable, with aging (spec §6.1). */
class AccountsPayableReport extends AgingReport
{
    public static function key(): string
    {
        return 'accounts-payable';
    }

    public function label(): string
    {
        return __('Accounts Payable');
    }

    public function description(): string
    {
        return __('What the company owes each supplier, and how long it has been overdue.');
    }

    protected function receivable(): bool
    {
        return false;
    }
}
