<?php

namespace App\Selling\Controllers;

use App\Metadata\DocumentController;
use App\Models\Document;
use App\Models\User;
use App\Selling\PriceLookup;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** An item's price in a price list, per unit, from a date (spec §6.3). */
class ItemPriceController extends DocumentController
{
    /** A new price starts on the list sales use; a buying price is chosen on purpose. */
    public function newValues(): array
    {
        return array_filter(['price_list_id' => PriceLookup::mainList()]);
    }

    /** Tills fetch items changed since; a price that is gone is a change to its item. */
    public function beforeDelete(Document $document, ?User $user): void
    {
        DB::table('items')->where('id', $document->item_id)->update(['updated_at' => now()]);
    }

    public function validate(array $data, ?Document $existing): void
    {
        $item = DB::table('items')->find($data['item_id']);
        $errors = [];

        if (bccomp((string) $data['price_list_rate'], '0', 3) < 0) {
            $errors['price_list_rate'] = __('The price can\'t be negative.');
        }
        if (filled($data['uom_id'] ?? null) && (int) $data['uom_id'] !== (int) $item?->stock_uom_id
            && ! DB::table('item_uoms')->where(['parent_type' => 'item', 'parent_id' => $data['item_id'], 'uom_id' => $data['uom_id']])->exists()) {
            $errors['uom_id'] = __(':item has no conversion for this unit. Add it under the item\'s Other Units first.', ['item' => $item?->item_name]);
        }

        $duplicate = DB::table('item_prices')->where(['item_id' => $data['item_id'], 'price_list_id' => $data['price_list_id']])
            ->where(fn ($q) => filled($data['uom_id'] ?? null) ? $q->where('uom_id', $data['uom_id']) : $q->whereNull('uom_id'))
            ->where(fn ($q) => filled($data['valid_from'] ?? null) ? $q->where('valid_from', $data['valid_from']) : $q->whereNull('valid_from'))
            ->when($existing, fn ($q) => $q->where('id', '<>', $existing->getKey()))->exists();
        if ($duplicate) {
            $errors['price_list_rate'] = __('This item already has a price in this list for this unit and date. Change that one, or give this one another "Valid From" date.');
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }
}
