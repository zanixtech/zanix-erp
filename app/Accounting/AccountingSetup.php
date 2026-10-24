<?php

namespace App\Accounting;

use App\Models\Account;
use App\Models\Company;
use App\Models\CostCenter;
use App\Models\DocType;
use App\Models\FiscalYear;
use App\Models\NamingSeries;

/**
 * What every new company gets (spec §5.1): the default chart of accounts,
 * a main cost centre, journal entry numbering and a fiscal year (the
 * calendar year; each company can change it, decided by Aga).
 */
class AccountingSetup
{
    public function __construct(private readonly ChartOfAccounts $chart) {}

    public function forCompany(Company $company, string $chartTemplate = ChartOfAccounts::DEFAULT_TEMPLATE): void
    {
        if (! Account::query()->where('company_id', $company->id)->exists()) {
            $this->chart->install($company, $chartTemplate);
        }

        if (! $company->default_cost_center_id) {
            $main = CostCenter::query()->firstOrCreate(
                ['company_id' => $company->id, 'cost_center_name' => __('Main').' - '.$company->abbreviation],
                ['is_group' => false, 'is_enabled' => true],
            );
            $company->forceFill(['default_cost_center_id' => $main->id])->save();
        }

        if ($journal = DocType::query()->where('name', 'journal_entry')->first()) {
            NamingSeries::query()->firstOrCreate(
                ['doc_type_id' => $journal->id, 'company_id' => null, 'pattern' => 'JV-.YYYY.-.#####'],
                ['is_default' => true],
            );
        }

        if (! FiscalYear::query()->where('company_id', $company->id)->exists()) {
            FiscalYear::query()->create([
                'company_id' => $company->id,
                'year_name' => (string) now()->year,
                'year_start_date' => now()->startOfYear()->toDateString(),
                'year_end_date' => now()->endOfYear()->toDateString(),
            ]);
        }
    }
}
