<?php

namespace App\Inventory\Controllers;

use App\Metadata\DocumentController;
use App\Models\Document;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Batches of an item, with manufacturing and expiry dates (spec §6.2). */
class BatchController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        $item = DB::table('items')->find($data['item_id']);
        if (! $item || ! $item->has_batch_no) {
            throw ValidationException::withMessages(['item_id' => __('This item doesn\'t use batch numbers. Tick "Has Batch Numbers" on the item first.')]);
        }

        $taken = DB::table('batches')->where('item_id', $item->id)->whereRaw('lower(batch_no) = ?', [mb_strtolower(trim((string) $data['batch_no']))])
            ->when($existing, fn ($q) => $q->where('id', '<>', $existing->getKey()))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['batch_no' => __(':item already has batch :batch.', ['item' => $item->item_name, 'batch' => trim((string) $data['batch_no'])])]);
        }

        if (filled($data['manufacturing_date'] ?? null) && filled($data['expiry_date'] ?? null) && Carbon::parse($data['expiry_date'])->lt(Carbon::parse($data['manufacturing_date']))) {
            throw ValidationException::withMessages(['expiry_date' => __('The expiry date must be after the manufacturing date.')]);
        }

        if ($existing && (int) $data['item_id'] !== (int) $existing->item_id && DB::table('stock_ledger_entries')->where('batch_id', $existing->getKey())->exists()) {
            throw ValidationException::withMessages(['item_id' => __('This batch has stock movements, so its item can\'t change.')]);
        }
    }
}
