<?php

namespace App\Inventory\Controllers;

use App\Metadata\DocumentController;
use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Serial numbers, usually created when first received; where each one is comes from its movements. */
class SerialNoController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        $item = DB::table('items')->find($data['item_id']);
        if (! $item || ! $item->has_serial_no) {
            throw ValidationException::withMessages(['item_id' => __('This item doesn\'t use serial numbers. Tick "Has Serial Numbers" on the item first.')]);
        }

        $taken = DB::table('serial_nos')->where(['item_id' => $item->id, 'serial_no' => trim((string) $data['serial_no'])])
            ->when($existing, fn ($q) => $q->where('id', '<>', $existing->getKey()))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['serial_no' => __(':item already has serial number :serial.', ['item' => $item->item_name, 'serial' => trim((string) $data['serial_no'])])]);
        }

        if ($existing && DB::table('serial_no_moves')->where('serial_no_id', $existing->getKey())->exists()
            && ((int) $data['item_id'] !== (int) $existing->item_id || trim((string) $data['serial_no']) !== $existing->serial_no)) {
            throw ValidationException::withMessages(['serial_no' => __('This serial number has stock movements, so it can\'t be renamed or moved to another item.')]);
        }
    }
}
