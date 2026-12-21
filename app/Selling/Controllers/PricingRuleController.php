<?php

namespace App\Selling\Controllers;

use App\Metadata\DocumentController;
use App\Models\Document;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A pricing rule or promotion (spec §6.3): what it applies to, and what it gives. */
class PricingRuleController extends DocumentController
{
    public function prepare(array $data): array
    {
        // Only the target the rule applies on is kept.
        foreach (['Item' => 'item_id', 'Brand' => 'brand_id', 'Item Group' => 'item_group_id'] as $on => $field) {
            if (($data['apply_on'] ?? null) !== $on) {
                $data[$field] = null;
            }
        }
        if (($data['applies_to'] ?? 'Selling') === 'Selling') {
            $data['supplier_id'] = null;
        } else {
            $data['customer_id'] = $data['customer_group_id'] = $data['territory_id'] = null;
        }

        return $data;
    }

    public function validate(array $data, ?Document $existing): void
    {
        $errors = [];
        $target = ['Item' => ['item_id', __('Choose the item.')], 'Brand' => ['brand_id', __('Choose the brand.')], 'Item Group' => ['item_group_id', __('Choose the item group.')]][$data['apply_on']] ?? null;
        if ($target && blank($data[$target[0]] ?? null)) {
            $errors[$target[0]] = $target[1];
        }
        if (filled($data['valid_from'] ?? null) && filled($data['valid_upto'] ?? null) && $data['valid_upto'] < $data['valid_from']) {
            $errors['valid_upto'] = __('"Valid Until" must be on or after "Valid From".');
        }
        $positive = fn (string $field) => Decimal::is($data[$field] ?? null) && bccomp((string) $data[$field], '0', 9) > 0;
        match ($data['rule_type']) {
            'Discount %' => $positive('discount_percentage') && bccomp((string) $data['discount_percentage'], '100', 9) <= 0 ?: $errors['discount_percentage'] = __('Enter a discount from 0 to 100%.'),
            'Discount Amount' => $positive('discount_amount') ?: $errors['discount_amount'] = __('Enter the amount off each unit.'),
            'Fixed Rate' => Decimal::is($data['fixed_rate'] ?? null) && bccomp((string) $data['fixed_rate'], '0', 3) >= 0 ?: $errors['fixed_rate'] = __('Enter the price per unit.'),
            'Free Item' => null,
        };
        if ($data['rule_type'] === 'Free Item') {
            if (! $positive('min_qty')) {
                $errors['min_qty'] = __('Enter how many must be bought, for example 2 for "buy 2 get 1 free".');
            }
            if (! $positive('free_qty')) {
                $errors['free_qty'] = __('Enter how many are given free.');
            }
            if (filled($data['free_item_id'] ?? null) && DB::table('items')->where('id', $data['free_item_id'])->value('has_variants')) {
                $errors['free_item_id'] = __('Choose a variant, not the template: the free item has to be one exact item.');
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }
}
