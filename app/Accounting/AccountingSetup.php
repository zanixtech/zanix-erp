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
 * a main cost centre, journal entry and year closing numbering and a fiscal year (the
 * calendar year; each company can change it, decided by Aga).
 */
class AccountingSetup
{
    public function __construct(private readonly ChartOfAccounts $chart) {}

    public function forCompany(Company $company, ?string $chartTemplate = null): void
    {
        if (! Account::query()->where('company_id', $company->id)->exists()) {
            $this->chart->install($company, $chartTemplate);
        } else {
            $this->chart->syncNames($company); // the template's names in other languages, for companies made before them
        }

        if (! $company->default_cost_center_id) {
            $main = CostCenter::query()->firstOrCreate(
                ['company_id' => $company->id, 'cost_center_name' => __('Main').' - '.$company->abbreviation],
                ['is_group' => false, 'is_enabled' => true],
            );
            $company->forceFill(['default_cost_center_id' => $main->id])->save();
        }

        foreach (['journal_entry' => 'JV-.YYYY.-.#####', 'year_closing' => 'YC-.YYYY.-.###', 'budget' => 'BUD-.YYYY.-.###'] as $docType => $pattern) {
            if ($type = DocType::query()->where('name', $docType)->first()) {
                NamingSeries::query()->firstOrCreate(
                    ['doc_type_id' => $type->id, 'company_id' => null, 'pattern' => $pattern],
                    ['is_default' => true],
                );
            }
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
