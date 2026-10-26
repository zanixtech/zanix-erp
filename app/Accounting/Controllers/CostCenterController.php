<?php

namespace App\Accounting\Controllers;

use App\Metadata\DocumentController;
use App\Models\CostCenter;
use App\Models\Document;
use Illuminate\Validation\ValidationException;

/** Cost centres: spending per branch or project (spec §6.1). */
class CostCenterController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        if (filled($data['parent_cost_center_id'] ?? null)) {
            $parent = CostCenter::query()->find($data['parent_cost_center_id']);
            if (! $parent || $parent->company_id !== (int) $data['company_id'] || ! $parent->is_group) {
                throw ValidationException::withMessages(['parent_cost_center_id' => __('The parent must be a group cost center of the same company.')]);
            }
            if ($existing && (int) $data['parent_cost_center_id'] === (int) $existing->getKey()) {
                throw ValidationException::withMessages(['parent_cost_center_id' => __('A cost center can\'t be its own parent.')]);
            }
        }
    }
}
