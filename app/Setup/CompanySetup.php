<?php

namespace App\Setup;

use App\Accounting\AccountingSetup;
use App\Inventory\InventorySetup;
use App\Models\Company;
use App\Selling\SellingSetup;

/** Everything a new company gets, module by module (spec §5.1). Safe to run again. */
class CompanySetup
{
    public function __construct(
        private readonly AccountingSetup $accounting,
        private readonly InventorySetup $inventory,
        private readonly SellingSetup $selling,
    ) {}

    public function forCompany(Company $company, ?string $chartTemplate = null): void
    {
        $this->accounting->forCompany($company, $chartTemplate);
        $this->inventory->forCompany($company);
        $this->selling->forCompany($company);
    }
}
