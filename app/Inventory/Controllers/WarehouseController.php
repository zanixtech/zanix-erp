<?php

namespace App\Inventory\Controllers;

use App\Inventory\TreeRules;
use App\Metadata\DocumentController;
use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Warehouses per company, in a tree; one or more "in transit" warehouses hold goods on the road (spec §6.2). */
class WarehouseController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        $companyId = (int) $data['company_id'];
        TreeRules::check('warehouses', 'parent_warehouse_id', $data, $existing?->getKey(), __('warehouse of the same company'), fn ($parent) => (int) $parent->company_id === $companyId);

        if (! empty($data['is_group']) && ! empty($data['is_transit'])) {
            throw ValidationException::withMessages(['is_transit' => __('An in-transit warehouse holds goods, so it can\'t be a group.')]);
        }

        if ($existing && DB::table('stock_ledger_entries')->where('warehouse_id', $existing->getKey())->exists()) {
            if (! empty($data['is_group'])) {
                throw ValidationException::withMessages(['is_group' => __('This warehouse has stock movements, so it can\'t become a group.')]);
            }
            if ((int) $data['company_id'] !== (int) $existing->company_id) {
                throw ValidationException::withMessages(['company_id' => __('This warehouse has stock movements, so it stays with its company.')]);
            }
        }

        $duplicate = DB::table('warehouses')->where('company_id', $companyId)->whereRaw('lower(warehouse_name) = ?', [mb_strtolower(trim((string) $data['warehouse_name']))])
            ->when($existing, fn ($q) => $q->where('id', '<>', $existing->getKey()))->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['warehouse_name' => __('This company already has a warehouse called ":name". Use another name.', ['name' => trim((string) $data['warehouse_name'])])]);
        }
    }
}
