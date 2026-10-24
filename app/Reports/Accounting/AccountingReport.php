<?php

namespace App\Reports\Accounting;

use App\Accounting\FiscalYears;
use App\Models\Account;
use App\Models\Company;
use App\Models\DocType;
use App\Models\User;
use App\Permissions\Permissions;
use App\Reports\Report;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** Shared filters and checks for the accounting reports. */
abstract class AccountingReport extends Report
{
    /** @return array<int, string> companies the user may see */
    protected function companies(User $user): array
    {
        $allowed = app(Permissions::class)->allowedIds($user, DocType::named('company'));

        return Company::query()->when($allowed !== null, fn ($q) => $q->whereKey($allowed))->orderBy('name')->pluck('name', 'id')->all();
    }

    protected function companyField(User $user): Select
    {
        return Select::make('company_id')->label(__('Company'))->options($this->companies($user))->required()->live()->selectablePlaceholder(false);
    }

    /** @return list<DatePicker> */
    protected function dateFields(): array
    {
        return [
            DatePicker::make('from_date')->label(__('From'))->required()->live(onBlur: true),
            DatePicker::make('to_date')->label(__('To'))->required()->live(onBlur: true)->afterOrEqual('from_date'),
        ];
    }

    /** @return array{company_id: ?int, from_date: string, to_date: string} the user's company and the fiscal year around today */
    protected function baseDefaults(User $user): array
    {
        $company = $user->currentCompany();
        $allowed = array_keys($this->companies($user));
        $companyId = $company && in_array($company->id, $allowed, true) ? $company->id : ($allowed[0] ?? null);
        $year = $companyId ? app(FiscalYears::class)->for($companyId, now()) : null;

        return [
            'company_id' => $companyId,
            'from_date' => ($year?->year_start_date ?? now()->startOfYear())->toDateString(),
            'to_date' => ($year?->year_end_date ?? now()->endOfYear())->toDateString(),
        ];
    }

    /** The company from the filters, refused when the user may not see it. */
    protected function company(array $filters, User $user): Company
    {
        $id = (int) ($filters['company_id'] ?? 0);
        if (! array_key_exists($id, $this->companies($user))) {
            throw ValidationException::withMessages(['company_id' => __('Choose a company you have access to.')]);
        }

        return Company::query()->with('defaultCurrency')->findOrFail($id);
    }

    /** @return array{0: string, 1: string} */
    protected function dates(array $filters): array
    {
        $from = Carbon::parse($filters['from_date'] ?? now())->toDateString();
        $to = Carbon::parse($filters['to_date'] ?? now())->toDateString();
        if ($to < $from) {
            throw ValidationException::withMessages(['to_date' => __('The "To" date must be on or after the "From" date.')]);
        }

        return [$from, $to];
    }

    /** @return Collection<int, Account> the company's accounts, in chart order */
    protected function accounts(Company $company): Collection
    {
        return Account::query()->where('company_id', $company->id)->get()
            ->sort(fn (Account $a, Account $b) => strnatcmp((string) $a->account_number, (string) $b->account_number) ?: strcmp($a->account_name, $b->account_name))
            ->values();
    }

    /** @return array<int, string> id => "1110 · Cash", for pickers */
    protected function accountOptions(?int $companyId): array
    {
        if (! $companyId) {
            return [];
        }

        return $this->accounts(Company::query()->findOrFail($companyId))->mapWithKeys(fn (Account $a) => [$a->id => $a->label()])->all();
    }

    protected static function decimals(Company $company): int
    {
        return (int) ($company->defaultCurrency?->fraction_digits ?? 0);
    }
}
