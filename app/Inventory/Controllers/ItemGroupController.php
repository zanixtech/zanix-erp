<?php

namespace App\Inventory\Controllers;

use App\Accounting\Taxes\TaxAccounts;
use App\Inventory\TreeRules;
use App\Metadata\DocumentController;
use App\Models\Document;
use Illuminate\Validation\ValidationException;

/** Item groups: a tree, e.g. All Item Groups › Electronics › Phones. */
class ItemGroupController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        TreeRules::check('item_groups', 'parent_item_group_id', $data, $existing?->getKey(), __('item group'));
        if ($errors = TaxAccounts::checkItemTaxes($data['taxes'] ?? [])) {
            throw ValidationException::withMessages($errors);
        }
    }
}
