<?php

namespace App\Inventory\Controllers;

use App\Metadata\DocumentController;
use App\Models\Document;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Product bundles (spec §6.2, ERPNext style): several items sold as one. The
 * bundle item keeps no stock; selling it takes the components out of stock
 * and costs what they cost (Selling uses this).
 */
class ProductBundleController extends DocumentController
{
    public function prepare(array $data): array
    {
        $data['bundle_name'] = filled($data['item_id'] ?? null) ? DB::table('items')->where('id', $data['item_id'])->value('item_name') : null;

        return $data;
    }

    public function validate(array $data, ?Document $existing): void
    {
        $bundle = DB::table('items')->find($data['item_id']);
        if (! $bundle || $bundle->is_stock_item || $bundle->has_variants) {
            throw ValidationException::withMessages(['item_id' => __('The bundle item must be an item with "Keep Stock" off (the bundle has no stock of its own), and not a template.')]);
        }

        $errors = [];
        $seen = [];
        $bundles = DB::table('product_bundles')->pluck('item_id')->map(fn ($id) => (int) $id)->all();
        foreach ($data['items'] ?? [] as $i => $row) {
            $n = $i + 1;
            $item = DB::table('items')->find($row['item_id'] ?? null);
            if (! $item || ! $item->is_stock_item || $item->has_variants || (int) $item->id === (int) $bundle->id || in_array((int) $item->id, $bundles, true)) {
                $errors["items.{$i}.item_id"] = __('Row :n: choose an item that keeps stock (not a template or another bundle).', ['n' => $n]);
            } elseif ($item->has_batch_no || $item->has_serial_no) {
                $errors["items.{$i}.item_id"] = __('Row :n: :item uses batch or serial numbers. A bundle\'s sale can\'t say which of them left, so sell it on its own row instead.', ['n' => $n, 'item' => $item->item_name]);
            } elseif (isset($seen[$item->id])) {
                $errors["items.{$i}.item_id"] = __('Row :n: :item is already in row :first; put its whole quantity on one row.', ['n' => $n, 'item' => $item->item_name, 'first' => $seen[$item->id]]);
            } else {
                $seen[$item->id] = $n;
            }
            if (! Decimal::is($row['qty'] ?? null) || bccomp((string) $row['qty'], '0', 9) <= 0) {
                $errors["items.{$i}.qty"] = __('Row :n: the quantity must be more than 0.', ['n' => $n]);
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }
}
