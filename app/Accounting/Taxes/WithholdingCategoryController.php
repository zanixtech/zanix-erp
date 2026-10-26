<?php

namespace App\Accounting\Taxes;

use App\Metadata\DocumentController;
use App\Models\Document;

/** Withholding tax categories (spec §6.1), like ERPNext's Tax Withholding Category. */
class WithholdingCategoryController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        TaxAccounts::check([['account_id' => $data['account_id'], 'rate' => $data['rate']]], 'row', (int) $data['company_id']);
    }
}
