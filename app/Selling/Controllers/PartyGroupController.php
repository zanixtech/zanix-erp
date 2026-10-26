<?php

namespace App\Selling\Controllers;

use App\Inventory\TreeRules;
use App\Metadata\DocumentController;
use App\Models\Document;

/** Customer and supplier groups: trees, e.g. All Customer Groups › Commercial › Wholesalers. */
class PartyGroupController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        $customer = array_key_exists('customer_group_name', $data);
        TreeRules::check($customer ? 'customer_groups' : 'supplier_groups', $customer ? 'parent_customer_group_id' : 'parent_supplier_group_id',
            $data, $existing?->getKey(), $customer ? __('customer group') : __('supplier group'));
    }
}
