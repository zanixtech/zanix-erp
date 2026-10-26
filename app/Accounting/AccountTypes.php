<?php

namespace App\Accounting;

/** Root and account types of the chart of accounts (ERPNext's, for migration, spec §9.4). */
final class AccountTypes
{
    public const ROOT_TYPES = ['Asset', 'Liability', 'Equity', 'Income', 'Expense'];

    public const ACCOUNT_TYPES = [
        'Bank', 'Cash', 'Receivable', 'Payable', 'Tax', 'Stock', 'Stock Adjustment', 'Stock Received But Not Billed',
        'Fixed Asset', 'Accumulated Depreciation', 'Depreciation', 'Cost of Goods Sold', 'Equity',
        'Income Account', 'Expense Account', 'Temporary',
    ];

    public const ENTRY_TYPES = ['Journal Entry', 'Opening Entry', 'Bank Entry', 'Cash Entry', 'Contra Entry', 'Depreciation Entry', 'Exchange Rate Revaluation'];

    /** Debit-normal roots grow with debits; the others with credits. */
    public static function isDebitNormal(string $rootType): bool
    {
        return in_array($rootType, ['Asset', 'Expense'], true);
    }
}
