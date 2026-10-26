<?php

namespace App\Accounting\Controllers;

use App\Metadata\DocumentController;
use App\Models\Account;
use App\Models\Document;
use Illuminate\Validation\ValidationException;

/** An asset category holds the accounts and usual depreciation of its assets (spec §6.1). */
class AssetCategoryController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        $errors = [];
        foreach (['fixed_asset_account_id' => 'Asset', 'accumulated_depreciation_account_id' => null, 'depreciation_expense_account_id' => 'Expense'] as $field => $root) {
            $account = Account::query()->find($data[$field] ?? null);
            if (! $account || $account->company_id !== (int) $data['company_id'] || $account->is_group || ($root && $account->root_type !== $root)) {
                $errors[$field] = $root ? __('Choose an account of this company that is not a group (:root).', ['root' => __($root)]) : __('Choose an account of this company that is not a group.');
            }
        }
        $errors += AssetController::settingsErrors($data, false);
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }
}
