<?php

namespace App\Accounting\Controllers;

use App\Metadata\DocumentController;
use App\Models\Account;
use App\Models\Document;
use Illuminate\Validation\ValidationException;

/** Each payment method is linked to its own account (spec §6.1). */
class PaymentMethodController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        $account = Account::query()->find($data['account_id']);

        if (! $account || $account->company_id !== (int) $data['company_id'] || $account->is_group) {
            throw ValidationException::withMessages(['account_id' => __('Choose a non-group account of this company, usually a Cash or Bank account.')]);
        }
        $fee = filled($data['fee_account_id'] ?? null) ? Account::query()->find($data['fee_account_id']) : null;
        if (filled($data['fee_account_id'] ?? null) && (! $fee || $fee->company_id !== (int) $data['company_id'] || $fee->is_group || $fee->root_type !== 'Expense')) {
            throw ValidationException::withMessages(['fee_account_id' => __('Choose an expense account of this company that is not a group, for example Bank Charges.')]);
        }
    }
}
