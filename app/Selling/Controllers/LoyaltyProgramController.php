<?php

namespace App\Selling\Controllers;

use App\Metadata\DocumentController;
use App\Models\Account;
use App\Models\Document;
use App\Support\Decimal;
use Illuminate\Validation\ValidationException;

/** A loyalty program (spec §6.3): how points are earned, what they are worth, when they expire. */
class LoyaltyProgramController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        $errors = [];
        foreach (['amount_per_point' => __('Enter how much must be spent for 1 point.'), 'point_value' => __('Enter what 1 point is worth.')] as $field => $message) {
            if (! Decimal::is($data[$field] ?? null) || bccomp((string) $data[$field], '0', 3) <= 0) {
                $errors[$field] = $message;
            }
        }
        $account = Account::query()->find($data['expense_account_id'] ?? null);
        if (! $account || $account->company_id !== (int) $data['company_id'] || $account->is_group || $account->root_type !== 'Expense') {
            $errors['expense_account_id'] = __('Choose an expense account of this company that is not a group.');
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }
}
