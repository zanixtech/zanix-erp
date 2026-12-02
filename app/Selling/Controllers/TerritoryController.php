<?php

namespace App\Selling\Controllers;

use App\Inventory\TreeRules;
use App\Metadata\DocumentController;
use App\Models\Document;

/** Territories: a tree, e.g. All Territories › Erbil › Erbil Zone 1. */
class TerritoryController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        TreeRules::check('territories', 'parent_territory_id', $data, $existing?->getKey(), __('territory'));
    }
}
