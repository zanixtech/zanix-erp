<?php

namespace App\Reports\Accounting;

use App\Accounting\ExchangeRates;
use App\Accounting\FiscalYears;
use App\Models\Account;
use App\Models\Company;
use App\Models\Currency;
use App\Models\DocType;
use App\Models\GlEntry;
use App\Models\User;
use App\Permissions\Permissions;
use App\Reports\Report;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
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

    /**
     * Debit minus credit per account (own lines only) for a period. $from null
     * means from the beginning. Year-closing entries can be left out, so a
     * closed year still shows its income and expenses.
     *
     * @return array<int, string>
     */
    protected function ownBalances(Company $company, ?string $from, string $to, bool $withClosing = true): array
    {
        return GlEntry::query()->where(['company_id' => $company->id, 'is_cancelled' => false])
            ->when($from, fn ($q) => $q->where('posting_date', '>=', $from))->where('posting_date', '<=', $to)
            ->when(! $withClosing, fn ($q) => $q->where('voucher_type', '<>', 'year_closing'))
            ->groupBy('account_id')->selectRaw('account_id, sum(debit) - sum(credit) as balance')
            ->pluck('balance', 'account_id')->map(fn ($b) => bcadd((string) $b, '0', 3))->all();
    }

    /**
     * Own balances added up into every group above.
     *
     * @param  array<int, string>  $own
     * @return array<int, string>
     */
    protected function rollUp(Collection $accounts, array $own): array
    {
        $byId = $accounts->keyBy('id');
        $rolled = $accounts->mapWithKeys(fn (Account $a) => [$a->id => '0'])->all();
        foreach ($own as $id => $balance) {
            for ($at = $id, $guard = 0; $at && $guard < 30 && isset($rolled[$at]); $at = $byId->get($at)?->parent_account_id, $guard++) {
                $rolled[$at] = bcadd($rolled[$at], $balance, 3);
            }
        }

        return $rolled;
    }

    /** @return array<int, int> account id => depth (roots are 0) */
    protected function depths(Collection $accounts): array
    {
        $byId = $accounts->keyBy('id');
        $depths = [];
        foreach ($accounts as $a) {
            $d = 0;
            for ($p = $a->parent_account_id; $p && $d < 30; $p = $byId->get($p)?->parent_account_id) {
                $d++;
            }
            $depths[$a->id] = $d;
        }

        return $depths;
    }

    /** @return list<Component> detail level and presentation currency */
    protected function presentationFields(): array
    {
        return [
            Select::make('level')->label(__('Detail'))->live()->selectablePlaceholder(false)
                ->options(['1' => __('Level 1 (main groups)'), '2' => __('Level 2'), '3' => __('Level 3'), '4' => __('Level 4'), '5' => __('Level 5'), 'all' => __('Every account')]),
            Select::make('currency_id')->label(__('Show in currency'))->live()->selectablePlaceholder(false)
                ->options(fn () => Currency::query()->where('is_enabled', true)->orderBy('code')->pluck('code', 'id')->all())
                ->helperText(__('For example IQD for official statements of a USD company. Converted at one rate per column.')),
            TextInput::make('conversion_rate')->label(__('Conversion rate'))->numeric()->live(onBlur: true)
                ->visible(fn (Get $get) => $get('currency_id') && $get('company_id') && (int) $get('currency_id') !== (int) Company::query()->whereKey($get('company_id'))->value('default_currency_id'))
                ->helperText(__('Leave empty to use your exchange rate for the statement date.')),
        ];
    }

    /** @return array{level: string, currency_id: ?int, conversion_rate: null} */
    protected function presentationDefaults(?int $companyId): array
    {
        return ['level' => '3', 'currency_id' => $companyId ? Company::query()->whereKey($companyId)->value('default_currency_id') : null, 'conversion_rate' => null];
    }

    /**
     * The rate to show amounts in the chosen currency on $date, and a note
     * saying which rate was used.
     *
     * @return array{rate: string, currency: Currency, decimals: int, note: ?string}
     */
    protected function presentation(Company $company, array $filters, string $date): array
    {
        $target = Currency::query()->find($filters['currency_id'] ?? null) ?? $company->defaultCurrency;
        if (! $target || $target->id === $company->default_currency_id) {
            return ['rate' => '1', 'currency' => $company->defaultCurrency, 'decimals' => self::decimals($company), 'note' => null];
        }

        $from = $company->defaultCurrency?->code;
        if (is_numeric($filters['conversion_rate'] ?? null) && bccomp((string) $filters['conversion_rate'], '0', 9) > 0) {
            $rate = (string) $filters['conversion_rate'];
            $note = __('Converted from :from to :to at 1 :from = :rate :to (rate typed for this report).', ['from' => $from, 'to' => $target->code, 'rate' => $rate]);
        } else {
            $found = app(ExchangeRates::class)->rate($company->id, $company->default_currency_id, $target->id, $date, 'currency_id');
            $rate = $found['rate'];
            $note = __('Converted from :from to :to at 1 :from = :rate :to, your rate of :date.', ['from' => $from, 'to' => $target->code, 'rate' => str_contains($rate, '.') ? rtrim(rtrim($rate, '0'), '.') : $rate, 'date' => $found['date']])
                .($found['stale'] ? ' '.__('No rate was entered for :wanted, so the latest earlier rate is used.', ['wanted' => $date]) : '');
        }

        return ['rate' => $rate, 'currency' => $target, 'decimals' => (int) $target->fraction_digits, 'note' => $note];
    }

    /** Previous fiscal year's matching date: the same day one year earlier. */
    protected static function yearEarlier(string $date): string
    {
        return Carbon::parse($date)->subYear()->toDateString();
    }

    /**
     * One part of a statement (for example Assets): a heading, the accounts of
     * these root types down to the detail level, and a total, for each column.
     * Amounts are shown in their natural sign: debit for assets and expenses,
     * credit for the others.
     *
     * @param  list<string>  $rootTypes
     * @param  array<string, array<int, string>>  $columns  column key => rolled-up debit minus credit per account
     * @param  array<string, string>  $rates  column key => conversion rate
     * @return array{rows: list<array<string, mixed>>, totals: array<string, string>}
     */
    protected function section(string $title, Collection $accounts, array $rootTypes, array $columns, bool $creditNatural, string $level, array $rates): array
    {
        $depths = $this->depths($accounts);
        $inSection = $accounts->filter(fn (Account $a) => in_array($a->root_type, $rootTypes, true))->keyBy('id');
        $sign = fn (string $v) => $creditNatural ? bcmul($v, '-1', 3) : $v;
        $show = fn (array $values) => collect($values)->contains(fn ($v) => bccomp($v, '0', 3) !== 0);

        $totals = array_fill_keys(array_keys($columns), '0');
        foreach ($inSection as $account) {
            if (! $inSection->has($account->parent_account_id)) {
                foreach ($columns as $key => $rolled) {
                    $totals[$key] = bcadd($totals[$key], $sign($rolled[$account->id] ?? '0'), 3);
                }
            }
        }

        $rows = [['account' => $title, '_bold' => true, '_indent' => 0]];
        foreach ($inSection as $account) {
            if ($level !== 'all' && $depths[$account->id] >= (int) $level) {
                continue;
            }
            $values = array_map(fn (array $rolled) => $sign($rolled[$account->id] ?? '0'), $columns);
            if (! $show($values)) {
                continue;
            }
            $rows[] = ['account' => $account->label(), '_indent' => $depths[$account->id] + 1, '_bold' => $account->is_group && $depths[$account->id] === 0]
                + collect($values)->map(fn (string $v, string $key) => ExchangeRates::convert($v, $rates[$key]))->all();
        }

        return ['rows' => $rows, 'totals' => collect($totals)->map(fn ($v, $key) => ExchangeRates::convert($v, $rates[$key]))->all()];
    }
}
