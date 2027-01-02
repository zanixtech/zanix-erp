<?php

namespace App\Pos\Controllers;

use App\Metadata\DocumentController;
use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A POS profile (spec §6.4): which warehouse, prices and payment methods a till uses. */
class PosProfileController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        $company = (int) $data['company_id'];
        $errors = [];
        $warehouse = DB::table('warehouses')->find($data['warehouse_id'] ?? null);
        if (! $warehouse || (int) $warehouse->company_id !== $company || $warehouse->is_group || $warehouse->is_transit || $warehouse->is_damaged) {
            $errors['warehouse_id'] = __('Choose a warehouse of this company that holds stock to sell (not a group, in transit or for damaged goods).');
        }
        $methods = DB::table('payment_methods')->where('company_id', $company)->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (! in_array((int) ($data['cash_method_id'] ?? 0), $methods, true)) {
            $errors['cash_method_id'] = __('Choose the cash payment method of this company.');
        }
        $seen = [(int) ($data['cash_method_id'] ?? 0) => 0];
        foreach ($data['methods'] ?? [] as $i => $row) {
            $id = (int) ($row['payment_method_id'] ?? 0);
            if (! in_array($id, $methods, true)) {
                $errors["methods.{$i}.payment_method_id"] = __('Row :n: choose a payment method of this company.', ['n' => $i + 1]);
            } elseif (isset($seen[$id])) {
                $errors["methods.{$i}.payment_method_id"] = __('Row :n: this method is already on the profile.', ['n' => $i + 1]);
            }
            $seen[$id] = $i;
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }
}
