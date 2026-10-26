<?php

namespace App\Accounting\Controllers;

use App\Billing\PlanLimits;
use App\Metadata\DocumentController;
use App\Models\Account;
use App\Models\Company;
use App\Models\Document;
use App\Setup\CompanySetup;
use Illuminate\Validation\ValidationException;

/** A new company gets its chart of accounts, cost centre, numbering and fiscal year (spec §5.1). */
class CompanyController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        if (! $existing) {
            app(PlanLimits::class)->checkCompanies();
        }
        $account = filled($data['retained_earnings_account_id'] ?? null) ? Account::query()->find($data['retained_earnings_account_id']) : null;

        if ($account && (! $existing || $account->company_id !== $existing->getKey() || $account->is_group || $account->root_type !== 'Equity')) {
            throw ValidationException::withMessages(['retained_earnings_account_id' => __('Choose an equity account of this company that is not a group, for example Retained Earnings.')]);
        }

        foreach (['default_inventory_account_id' => 'Asset', 'stock_adjustment_account_id' => null, 'stock_surplus_account_id' => null, 'default_cogs_account_id' => 'Expense', 'opening_stock_account_id' => null,
            'default_receivable_account_id' => 'Asset', 'default_payable_account_id' => 'Liability', 'default_income_account_id' => 'Income',
            'exchange_gain_account_id' => null, 'exchange_loss_account_id' => null, 'stock_received_not_billed_account_id' => 'Liability',
            'cheques_received_account_id' => 'Asset', 'cheques_issued_account_id' => 'Liability'] as $field => $root) {
            $account = filled($data[$field] ?? null) ? Account::query()->find($data[$field]) : null;
            if ($account && (! $existing || $account->company_id !== $existing->getKey() || $account->is_group || ($root && $account->root_type !== $root))) {
                throw ValidationException::withMessages([$field => $root
                    ? __('Choose an account of this company that is not a group (:root).', ['root' => __($root)])
                    : __('Choose an account of this company that is not a group.')]);
            }
        }
    }

    public function afterSave(Document $document, bool $created): void
    {
        if ($created) {
            app(CompanySetup::class)->forCompany(Company::query()->findOrFail($document->getKey()));
        }
    }
}
