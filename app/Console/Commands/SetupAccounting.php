<?php

namespace App\Console\Commands;

use App\Accounting\AccountingSetup;
use App\Models\Company;
use App\Models\Tenant;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('zanix:accounting:setup {--tenant=* : Only these tenant IDs}')]
#[Description('Give companies created before Accounting existed their chart of accounts, cost centre, numbering and fiscal year (safe to run again)')]
class SetupAccounting extends Command
{
    public function handle(AccountingSetup $setup): int
    {
        Tenant::query()->when($this->option('tenant'), fn ($q, $ids) => $q->whereIn('id', $ids))->lazyById()
            ->each(fn (Tenant $tenant) => $tenant->run(function () use ($setup, $tenant) {
                foreach (Company::query()->get() as $company) {
                    $setup->forCompany($company);
                    $this->components->task("{$tenant->name} · {$company->name}", fn () => true);
                }
            }));

        return self::SUCCESS;
    }
}
