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
    }
}
