<?php

namespace App\Selling\Controllers;

use App\Metadata\DocumentController;
use App\Models\Document;
use App\Support\Decimal;
use Illuminate\Validation\ValidationException;

/** A referral code (spec §6.3): where it comes from, its discount and its owner's reward. */
class ReferralCodeController extends DocumentController
{
    public function prepare(array $data): array
    {
        $data['code'] = filled($data['code'] ?? null) ? trim((string) $data['code']) : null;
        $data['source_type'] === 'Customer' ? $data['source_name'] = null : $data['customer_id'] = null;

        return $data;
    }

    public function validate(array $data, ?Document $existing): void
    {
        $errors = [];
        $data['source_type'] === 'Customer'
            ? (filled($data['customer_id'] ?? null) ?: $errors['customer_id'] = __('Choose the customer the code comes from.'))
            : (filled($data['source_name'] ?? null) ?: $errors['source_name'] = __('Enter the person, partner or campaign the code comes from.'));
        if (filled($data['discount_value'] ?? null) && (! Decimal::is($data['discount_value']) || bccomp((string) $data['discount_value'], '0', 9) < 0
            || ($data['discount_type'] === 'Percentage' && bccomp((string) $data['discount_value'], '100', 9) > 0))) {
            $errors['discount_value'] = __('Enter a discount from 0 to 100%, or a positive amount.');
        }
        if (filled($data['valid_from'] ?? null) && filled($data['valid_upto'] ?? null) && $data['valid_upto'] < $data['valid_from']) {
            $errors['valid_upto'] = __('"Valid Until" must be on or after "Valid From".');
        }
        $positive = fn (string $field) => Decimal::is($data[$field] ?? null) && bccomp((string) $data[$field], '0', 9) > 0;
        $reward = $data['reward_type'];
        if ($reward === 'Product') {
            $positive('reward_qty') && filled($data['reward_item_id'] ?? null) ?: $errors['reward_item_id'] = __('Choose the reward product and its quantity.');
        }
        if ($reward === 'Fixed Amount' && ! $positive('reward_amount')) {
            $errors['reward_amount'] = __('Enter the reward amount per referred invoice.');
        }
        if ($reward === 'Percent of Sales' && (! $positive('reward_percent') || bccomp((string) $data['reward_percent'], '100', 9) > 0)) {
            $errors['reward_percent'] = __('Enter the reward as a % of the sale, from 0 to 100.');
        }
        if ($reward !== 'None' && blank($data['expense_account_id'] ?? null)) {
            $errors['expense_account_id'] = __('Choose the expense account the rewards are charged to.');
        }
        if (in_array($reward, ['Fixed Amount', 'Percent of Sales', 'Decided Later'], true) && blank($data['payable_account_id'] ?? null)) {
            $errors['payable_account_id'] = __('Choose the liability account money rewards are owed in until paid.');
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }
}
