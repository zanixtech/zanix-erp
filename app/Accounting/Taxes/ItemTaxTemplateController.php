<?php

namespace App\Accounting\Taxes;

use App\Metadata\DocumentController;
use App\Models\Document;

/** Item tax templates: the rate of each tax for the items (or item groups) that use them (spec §6.1). */
class ItemTaxTemplateController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        TaxAccounts::check($data['rates'] ?? [], 'rates', (int) $data['company_id']);
    }
}
