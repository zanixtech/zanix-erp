<?php

namespace App\Inventory\Controllers;

use App\Metadata\DocumentController;
use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** User-defined attributes for variants (spec §6.2), e.g. Colour: Red (RED), Blue (BLU). */
class ItemAttributeController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        $errors = [];
        $values = $codes = [];

        foreach ($data['values'] ?? [] as $i => $row) {
            $n = $i + 1;
            $value = mb_strtolower(trim((string) ($row['attribute_value'] ?? '')));
            $code = mb_strtoupper(trim((string) ($row['abbreviation'] ?? '')));
            if (isset($values[$value])) {
                $errors["values.{$i}.attribute_value"] = __('Row :n: this value is already in row :first.', ['n' => $n, 'first' => $values[$value]]);
            }
            if ($code !== '' && isset($codes[$code])) {
                $errors["values.{$i}.abbreviation"] = __('Row :n: this short code is already used in row :first; each value needs its own.', ['n' => $n, 'first' => $codes[$code]]);
            }
            // A variant keeps several values of such an attribute separated by commas.
            if (! empty($data['allows_several']) && str_contains($value, ',')) {
                $errors["values.{$i}.attribute_value"] = __('Row :n: a value can\'t contain a comma when the attribute allows several values. Use another sign, e.g. "/".', ['n' => $n]);
            }
            $values[$value] = $n;
            $code !== '' && $codes[$code] = $n;
        }

        // A value that variants use can't disappear.
        if ($existing) {
            $used = DB::table('item_variant_attributes')->join('items', 'items.id', '=', 'item_variant_attributes.parent_id')
                ->where(['item_variant_attributes.parent_type' => 'item', 'item_variant_attributes.attribute_id' => $existing->getKey()])->whereNotNull('items.variant_of_id')
                ->pluck('item_variant_attributes.attribute_value')->unique();
            foreach ($used->flatMap(fn ($v) => explode(',', (string) $v))->map(fn ($v) => trim($v))->filter()->unique() as $value) {
                if (! isset($values[mb_strtolower($value)])) {
                    $errors['values'] = __('Variants use the value ":value", so it can\'t be removed.', ['value' => $value]);
                }
            }
            // Variants with several values can't go back to one each.
            if (empty($data['allows_several']) && $used->contains(fn ($v) => str_contains((string) $v, ','))) {
                $errors['allows_several'] = __('Some variants have several values of this attribute, so it must keep allowing several.');
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }
}
