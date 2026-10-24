<?php

namespace App\Inventory\Controllers;

use App\Metadata\DocumentController;
use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Items (spec §6.2): the code (document ID) and name are separate, an item
 * can have several barcodes, and other units convert to the stock unit.
 */
class ItemController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        $errors = [];

        $seen = [];
        foreach ($data['barcodes'] ?? [] as $i => $row) {
            $code = trim((string) ($row['barcode'] ?? ''));
            if (isset($seen[$code])) {
                $errors["barcodes.{$i}.barcode"] = __('Row :n: this barcode is already in row :first.', ['n' => $i + 1, 'first' => $seen[$code]]);

                continue;
            }
            $seen[$code] = $i + 1;

            $owner = DB::table('item_barcodes')->join('items', 'items.id', '=', 'item_barcodes.parent_id')
                ->where(['item_barcodes.parent_type' => 'item', 'item_barcodes.barcode' => $code])
                ->when($existing, fn ($q) => $q->where('items.id', '<>', $existing->getKey()))
                ->first(['items.name', 'items.item_name']);
            if ($owner) {
                $errors["barcodes.{$i}.barcode"] = __('Row :n: barcode :barcode belongs to item :code (:item). Each barcode is for one item.', ['n' => $i + 1, 'barcode' => $code, 'code' => $owner->name, 'item' => $owner->item_name]);
            }
        }

        $units = [];
        foreach ($data['uoms'] ?? [] as $i => $row) {
            $n = $i + 1;
            $uom = (int) ($row['uom_id'] ?? 0);
            if ($uom === (int) ($data['stock_uom_id'] ?? 0)) {
                $errors["uoms.{$i}.uom_id"] = __('Row :n: this is the stock unit already; its factor is always 1.', ['n' => $n]);
            } elseif (isset($units[$uom])) {
                $errors["uoms.{$i}.uom_id"] = __('Row :n: this unit is already in row :first.', ['n' => $n, 'first' => $units[$uom]]);
            }
            $units[$uom] = $n;

            if (! is_numeric($row['conversion_factor'] ?? null) || bccomp((string) $row['conversion_factor'], '0', 9) <= 0) {
                $errors["uoms.{$i}.conversion_factor"] = __('Row :n: the conversion factor must be more than 0.', ['n' => $n]);
            }
        }

        // Once stock has moved, its unit and whether it is counted can't change (the ledger is in that unit).
        if ($existing && DB::table('stock_ledger_entries')->where('item_id', $existing->getKey())->exists()) {
            if ((int) $data['stock_uom_id'] !== (int) $existing->stock_uom_id) {
                $errors['stock_uom_id'] = __('This item already has stock movements in its stock unit, so the stock unit can\'t change. Add the new unit under Other Units instead.');
            }
            if (empty($data['is_stock_item'])) {
                $errors['is_stock_item'] = __('This item already has stock movements, so it must keep stock.');
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }
}
