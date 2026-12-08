<?php

namespace Tests\Feature\Accounting;

use App\Accounting\ChartOfAccounts;
use App\Accounting\ChartTree;
use App\Accounting\Controllers\AccountController;
use App\Metadata\DataTranslations;
use App\Metadata\DocumentService;
use App\Metadata\LinkOptions;
use App\Models\Account;
use App\Models\Company;
use App\Models\CostCenter;
use App\Models\DocType;
use App\Models\FiscalYear;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountingSetupTest extends AccountingTestCase
{
    public function test_every_new_company_gets_a_chart_cost_center_and_fiscal_year(): void
    {
        $this->assertSame(53, Account::query()->where('company_id', $this->company->id)->count());
        $this->assertSame('Cash', $this->account('1110')->account_name);
        $this->assertSame('Current Assets', $this->account('1110')->parent->account_name);
        $this->assertSame('Asset', $this->account('1110')->root_type);
        $this->assertTrue($this->account('1100')->is_group);
        $this->assertSame('Main - AT', CostCenter::query()->findOrFail($this->company->default_cost_center_id)->cost_center_name);
        $this->assertSame((string) now()->year, FiscalYear::query()->where('company_id', $this->company->id)->value('year_name'));

        $second = app(DocumentService::class)->create(DocType::named('company'), ['name' => 'Second Co', 'abbreviation' => 'SC', 'default_currency_id' => $this->currencyId('USD')], $this->admin);
        $this->assertSame(53, Account::query()->where('company_id', $second->id)->count(), 'A company created on screen gets its chart too');
    }

    public function test_the_iraqi_unified_chart_installs_exactly_as_published(): void
    {
        $company = Company::query()->create(['name' => 'Iraqi Co', 'abbreviation' => 'IQ', 'default_currency_id' => $this->currencyId('IQD')]);

        $this->assertSame(1176, app(ChartOfAccounts::class)->install($company, 'iraqi_unified'));

        $find = fn (string $code) => Account::query()->where(['company_id' => $company->id, 'account_number' => $code])->sole();
        $this->assertSame('الأصول', $find('1')->account_name);
        $this->assertNull($find('1')->parent_account_id);
        $this->assertSame('نقدية لدى المصارف بالعملة المحلية', $find('13421')->account_name);
        $this->assertSame('1342', $find('13421')->parent->account_number);
        $this->assertSame('Bank', $find('13421')->account_type);
        $this->assertSame('Cash', $find('1343')->account_type);
        $this->assertSame('Payable', $find('23214')->account_type);
        $this->assertSame('Equity', $find('2611')->root_type, '26 حقوق الملكية is equity under root 2');
        $this->assertSame('Liability', $find('2')->root_type);
        $this->assertTrue($find('134')->is_group);
        $this->assertFalse($find('1343')->is_group);
        $this->assertSame(0, Account::query()->where('company_id', $company->id)->whereNull('parent_account_id')->where('account_number', '!=', '1')
            ->whereNotIn('account_number', ['2', '3', '4'])->count(), 'Only the four roots have no parent');
    }

    public function test_the_iraqi_chart_shows_its_names_in_the_users_language(): void
    {
        $company = Company::query()->create(['name' => 'Iraqi Co', 'abbreviation' => 'IQ', 'default_currency_id' => $this->currencyId('IQD')]);
        app(ChartOfAccounts::class)->install($company, 'iraqi_unified');
        $find = fn (string $code) => Account::query()->where(['company_id' => $company->id, 'account_number' => $code])->sole();
        $cash = $find('1343');
        $names = fn () => collect(['ar', 'en', 'ckb'])->mapWithKeys(function ($locale) use ($cash) {
            app()->setLocale($locale);
            DataTranslations::flush();

            return [$locale => $cash->label()];
        })->all();

        $this->assertSame(['ar' => '1343 · نقدية لدى الخزائن', 'en' => '1343 · Cash in safes', 'ckb' => '1343 · نەختینە لە قاسەکان'], $names(), 'Arabic stays the official name');
        $this->assertSame(2352, DB::table('data_translations')->where(['doc_type' => 'account', 'source' => 'chart'])->whereIn('doc_id', Account::query()->where('company_id', $company->id)->pluck('id'))->count());

        app()->setLocale('en');
        DataTranslations::flush();
        $tree = collect(app(ChartTree::class)->nodes($company))->keyBy('number');
        $this->assertSame('Cash at banks – local currency', $tree['13421']['name']);
        $this->withoutVite();
        $found = json_encode($this->get('http://acme.zanix.test/next/d/account?q='.urlencode('Cash in safes'))->inertiaProps('list.rows'), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Cash in safes', $found);
        $this->assertStringNotContainsString('نقدية لدى الخزائن', $found);
        $this->assertStringNotContainsString('Cash at banks – local currency', $found);
        $this->assertContains('Cash at banks – local currency · 13421', app(LinkOptions::class)->search('account', 'Cash at banks', ['company_id' => $company->id]));

        // A translation someone typed is theirs; a renamed account keeps its own name; Zanix's corrections reach the rest.
        app(DataTranslations::class)->save(DocType::named('account'), $cash->id, ['account_name' => ['en' => 'Main safe']]);
        $bank = $find('13421');
        $bank->update(['account_name' => 'مصرف الرافدين']);
        DB::table('data_translations')->where(['doc_type' => 'account', 'doc_id' => $bank->id])->delete();
        DB::table('data_translations')->where(['doc_type' => 'account', 'doc_id' => $find('1342')->id, 'locale' => 'en'])->update(['value' => 'Old wording']);

        app(ChartOfAccounts::class)->syncNames($company->refresh());
        DataTranslations::flush();

        $this->assertSame('1343 · Main safe', $cash->label());
        $this->assertSame('13421 · مصرف الرافدين', $bank->label());
        $this->assertSame('1342 · Cash at banks', $find('1342')->label());
    }

    public function test_equity_accounts_can_sit_under_a_liabilities_and_equity_group(): void
    {
        $this->assertTrue(AccountController::compatible('Liability', 'Equity'));
        $this->assertFalse(AccountController::compatible('Asset', 'Equity'));
    }

    public function test_templates_are_listed_and_a_chart_is_installed_once(): void
    {
        $this->assertArrayHasKey('standard', ChartOfAccounts::templates());
        $this->assertArrayHasKey('iraqi_unified', ChartOfAccounts::templates());

        $this->expectExceptionMessage('already has a chart of accounts');
        app(ChartOfAccounts::class)->install($this->company);
    }

    public function test_accounts_must_sit_in_a_group_of_the_same_root(): void
    {
        $service = app(DocumentService::class);
        $accounts = DocType::named('account');

        $account = $service->create($accounts, ['account_name' => 'Generator Fuel', 'account_number' => '5510', 'parent_account_id' => $this->account('5000')->id, 'root_type' => 'Expense'], $this->admin);
        $this->assertSame('Expenses', Account::query()->find($account->id)->parent->account_name);

        $this->assertRefused(fn () => $service->create($accounts, ['account_name' => 'X', 'parent_account_id' => $this->account('5100')->id, 'root_type' => 'Expense'], $this->admin),
            'parent_account_id', '5100 · Cost of Goods Sold isn\'t a group, so it can\'t hold other accounts.');
        $this->assertRefused(fn () => $service->create($accounts, ['account_name' => 'Y', 'parent_account_id' => $this->account('5000')->id, 'root_type' => 'Income'], $this->admin),
            'root_type', 'The root type must be the same as the parent account\'s (Expense).');
        $this->assertRefused(fn () => $service->create($accounts, ['account_name' => 'Z', 'account_number' => '1110', 'parent_account_id' => $this->account('1100')->id, 'root_type' => 'Asset'], $this->admin),
            'account_number', 'Account number 1110 is already used in this company.');
    }

    public function test_account_dropdowns_offer_only_what_fits_and_best_matches_first(): void
    {
        $options = app(LinkOptions::class)->search('account', 'rent', ['is_group' => false, 'company_id' => $this->company->id]);

        $this->assertSame('Rent · 5300', reset($options), 'Starts-with matches come first; groups like "Current Assets" are left out');
        $this->assertNotContains('Current Assets · 1100', $options);

        $line = DocType::named('journal_entry_account')->field('account_id');
        $this->assertSame(['is_group' => false, 'company_id' => 7], $line->resolvedLinkFilters(fn ($name) => $name === 'company_id' ? 7 : null));
    }

    public function test_fiscal_years_are_chosen_per_company_and_never_overlap(): void
    {
        $service = app(DocumentService::class);
        $years = DocType::named('fiscal_year');
        $next = now()->year + 1;

        $service->create($years, ['year_name' => "{$next}-".($next + 1), 'year_start_date' => "{$next}-01-01", 'year_end_date' => "{$next}-12-31"], $this->admin);

        $this->assertRefused(fn () => $service->create($years, ['year_name' => 'Overlap', 'year_start_date' => now()->year.'-07-01', 'year_end_date' => ($next).'-06-30'], $this->admin),
            'year_start_date', 'These dates overlap fiscal year');
        $this->assertRefused(fn () => $service->create($years, ['year_name' => 'Long', 'year_start_date' => ($next + 2).'-01-01', 'year_end_date' => ($next + 3).'-06-30'], $this->admin),
            'year_end_date', 'A fiscal year can be at most one year long');
    }

    protected function assertRefused(callable $call, string $key, string $startsWith): void
    {
        try {
            $call();
            $this->fail("Expected: {$startsWith}");
        } catch (ValidationException $e) {
            $this->assertStringStartsWith($startsWith, $e->errors()[$key][0] ?? json_encode($e->errors()));
        }
    }
}
