<?php

namespace Tests\Feature\Accounting;

use App\Accounting\ChartOfAccounts;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** What posted amounts mean stays: account type and currency, the defaults in use, and the currency a balance is written in. */
class AccountProtectionTest extends AccountingTestCase
{
    private DocumentService $documents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->documents = app(DocumentService::class);
    }

    public function test_type_and_currency_are_free_until_there_are_entries(): void
    {
        $account = $this->newAccount('Exports', '4000', 'Income');
        $this->change($account, ['account_currency_id' => $this->currencyId('USD')]);
        $this->change($account, ['account_currency_id' => null]);
        $this->change($account, ['root_type' => 'Expense', 'parent_account_id' => $this->account('5000')->id]);
        $this->assertSame('Expense', $account->refresh()->root_type);

        $this->documents->submit($this->journal([[$account->account_number, '1000', '0'], ['1110', '0', '1000']]), $this->admin);

        $this->assertStringContainsString('so its type must stay Expense', $this->refused($account, ['root_type' => 'Income', 'parent_account_id' => $this->account('4000')->id], 'root_type'));
        $this->assertStringContainsString('so its currency can\'t change', $this->refused($account, ['account_currency_id' => $this->currencyId('USD')], 'account_currency_id'));

        // The company's own currency, written out, is the same currency; names, numbers and groups stay free.
        $this->change($account, ['account_currency_id' => $this->company->default_currency_id, 'account_name' => 'Export costs', 'account_number' => '5999']);
        $this->assertSame('Export costs', $account->refresh()->account_name);
    }

    public function test_a_groups_type_stays_once_an_account_inside_it_has_entries(): void
    {
        $this->documents->submit($this->journal([['5200', '1000', '0'], ['1110', '0', '1000']]), $this->admin);

        $this->assertStringContainsString('so its type must stay Expense', $this->refused($this->account('5000'), ['root_type' => 'Income'], 'root_type'));
    }

    public function test_an_account_in_use_as_a_default_is_not_deleted(): void
    {
        $sales = $this->company->default_income_account_id;
        try {
            $this->documents->delete(Document::for(DocType::named('account'))->newQuery()->findOrFail($sales), $this->admin);
            $this->fail('The default sales account was deleted');
        } catch (ValidationException $e) {
            $this->assertStringContainsString("is the Sales Account of {$this->company->name}. Choose another account there first", $e->errors()['id'][0]);
        }
        $this->assertSame($sales, $this->company->refresh()->default_income_account_id);

        $fee = $this->newAccount('Transfer fees', '5000', 'Expense');
        DB::table('payment_methods')->where('method_name', 'Cash')->update(['fee_account_id' => $fee->id]);
        try {
            $this->documents->delete(Document::for(DocType::named('account'))->newQuery()->findOrFail($fee->id), $this->admin);
            $this->fail('A payment method\'s fee account was deleted');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('is the Fee Account of Cash', $e->errors()['id'][0]);
        }

        $unused = $this->newAccount('Unused', '5000', 'Expense');
        $this->documents->delete(Document::for(DocType::named('account'))->newQuery()->findOrFail($unused->id), $this->admin);
        $this->assertFalse(Account::query()->whereKey($unused->id)->exists());
    }

    public function test_receivables_stay_in_the_companys_currency(): void
    {
        $usd = $this->newAccount('Customers USD', '1100', 'Asset', $this->currencyId('USD'));

        $company = Document::for(DocType::named('company'))->newQuery()->findOrFail($this->company->id);
        $this->assertRefused(fn () => $this->documents->update($company, ['default_receivable_account_id' => $usd->id], $this->admin), 'default_receivable_account_id', 'kept in another currency');
        $this->assertRefused(fn () => $this->customer(['accounts' => [['company_id' => $this->company->id, 'receivable_account_id' => $usd->id]]]), 'accounts.0.receivable_account_id', 'kept in another currency');
        $territory = $this->documents->create(DocType::named('territory'), ['territory_name' => 'Erbil', 'parent_territory_id' => DB::table('territories')->whereNull('parent_territory_id')->value('id')], $this->admin);
        $this->assertRefused(fn () => $this->documents->update($territory, ['accounts' => [['company_id' => $this->company->id, 'receivable_account_id' => $usd->id]]], $this->admin), 'accounts.0.receivable_account_id', 'kept in another currency');

        $this->assertStringContainsString('is the Receivable Account of', $this->refused($this->account('1130'), ['account_currency_id' => $this->currencyId('USD')], 'account_currency_id'));
    }

    public function test_an_older_receivable_in_dollars_is_written_in_dollars(): void
    {
        $usd = $this->newAccount('Customers USD', '1100', 'Asset', $this->currencyId('USD'));
        $customer = $this->customer();
        // As a company may have set it before this was refused.
        DB::table('customer_accounts')->insert(['parent_type' => 'customer', 'parent_id' => $customer->id, 'parent_field' => 'accounts', 'idx' => 1, 'company_id' => $this->company->id, 'receivable_account_id' => $usd->id]);
        $this->documents->create(DocType::named('currency_exchange'), ['company_id' => $this->company->id, 'rate_date' => now()->toDateString(),
            'from_currency_id' => $this->currencyId('USD'), 'to_currency_id' => $this->currencyId('IQD'), 'exchange_rate' => '1500'], $this->admin);

        foreach ([['USD', '100', '150000.000'], ['IQD', '300000', '300000.000']] as [$currency, $rate, $base]) {
            $invoice = $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $customer->id, 'currency_id' => $this->currencyId($currency),
                'items' => [['item_id' => $this->service(), 'qty' => '1', 'rate' => $rate]]], $this->admin), $this->admin);
            $entry = DB::table('gl_entries')->where(['voucher_type' => 'sales_invoice', 'voucher_id' => $invoice->id, 'account_id' => $usd->id])->sole();
            $this->assertSame([$base, $currency === 'USD' ? '100.000' : '200.000', 0], [$entry->debit, $entry->debit_in_account_currency, bccomp($entry->exchange_rate, '1500', 9)], $currency);
        }

        // The customer can still be saved with the account they have.
        $this->documents->update($customer->refresh(), ['customer_name' => 'Dollar customer 2'], $this->admin);
        $this->assertSame('Dollar customer 2', $customer->refresh()->customer_name);
    }

    public function test_the_iraqi_chart_has_an_opening_stock_account(): void
    {
        $company = Company::query()->create(['name' => 'Iraqi Co', 'abbreviation' => 'IQ', 'default_currency_id' => $this->currencyId('IQD')]);
        app(ChartOfAccounts::class)->install($company, 'iraqi_unified');
        $number = fn () => Account::query()->whereKey($company->refresh()->opening_stock_account_id)->value('account_number');
        $this->assertSame('2631', $number());

        // Companies made before get it from the migration; one that chose its own keeps it.
        $migration = require database_path('migrations/tenant/2027_01_06_000001_set_opening_stock_account_on_iraqi_chart.php');
        $company->forceFill(['opening_stock_account_id' => null])->save();
        $migration->up();
        $this->assertSame('2631', $number());

        $own = Account::query()->where(['company_id' => $company->id, 'account_number' => '2614'])->value('id');
        $company->forceFill(['opening_stock_account_id' => $own])->save();
        $migration->up();
        $this->assertSame('2614', $number());
    }

    private function newAccount(string $name, string $parent, string $type, ?int $currency = null): Account
    {
        static $n = 7000;
        $id = $this->documents->create(DocType::named('account'), ['company_id' => $this->company->id, 'account_name' => $name, 'account_number' => (string) ++$n,
            'parent_account_id' => $this->account($parent)->id, 'root_type' => $type, 'account_currency_id' => $currency], $this->admin)->id;

        return Account::query()->findOrFail($id);
    }

    private function change(Account $account, array $data): void
    {
        $this->documents->update(Document::for(DocType::named('account'))->newQuery()->findOrFail($account->id), $data, $this->admin);
    }

    private function refused(Account $account, array $data, string $field): string
    {
        try {
            $this->change($account, $data);
        } catch (ValidationException $e) {
            return $e->errors()[$field][0] ?? json_encode($e->errors());
        }
        $this->fail('The change was accepted');
    }

    private function assertRefused(callable $work, string $field, string $message): void
    {
        try {
            $work();
        } catch (ValidationException $e) {
            $this->assertStringContainsString($message, $e->errors()[$field][0] ?? json_encode($e->errors()));

            return;
        }
        $this->fail("Accepted: {$field}");
    }

    private function customer(array $extra = []): Document
    {
        return $this->documents->create(DocType::named('customer'), $extra + ['name' => 'C-USD', 'phone' => self::uniquePhone(), 'customer_name' => 'Dollar customer',
            'customer_group_id' => DB::table('customer_groups')->where('is_group', false)->value('id')], $this->admin);
    }

    private function service(): int
    {
        return DB::table('items')->where('name', 'SERVICE')->value('id') ?? $this->documents->create(DocType::named('item'), ['name' => 'SERVICE', 'item_name' => 'Service', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
    }
}
