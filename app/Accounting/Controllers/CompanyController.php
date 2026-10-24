<?php

namespace App\Accounting\Controllers;

use App\Accounting\AccountingSetup;
use App\Metadata\DocumentController;
use App\Models\Company;
use App\Models\Document;

/** A new company gets its chart of accounts, cost centre, numbering and fiscal year (spec §5.1). */
class CompanyController extends DocumentController
{
    public function afterSave(Document $document, bool $created): void
    {
        if ($created) {
            app(AccountingSetup::class)->forCompany(Company::query()->findOrFail($document->getKey()));
        }
    }
}
