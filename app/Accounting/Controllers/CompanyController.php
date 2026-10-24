<?php

namespace App\Accounting\Controllers;

use App\Accounting\AccountingSetup;
use App\Metadata\DocumentController;
use App\Models\Account;
use App\Models\Company;
use App\Models\Document;
use Illuminate\Validation\ValidationException;

/** A new company gets its chart of accounts, cost centre, numbering and fiscal year (spec §5.1). */
class CompanyController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        $account = filled($data['retained_earnings_account_id'] ?? null) ? Account::query()->find($data['retained_earnings_account_id']) : null;

        if ($account && (! $existing || $account->company_id !== $existing->getKey() || $account->is_group || $account->root_type !== 'Equity')) {
            throw ValidationException::withMessages(['retained_earnings_account_id' => __('Choose an equity account of this company that is not a group, for example Retained Earnings.')]);
        }
    }

    public function afterSave(Document $document, bool $created): void
    {
        if ($created) {
            app(AccountingSetup::class)->forCompany(Company::query()->findOrFail($document->getKey()));
        }
    }
}
