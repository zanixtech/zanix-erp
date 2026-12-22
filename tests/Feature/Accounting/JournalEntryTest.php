<?php

namespace Tests\Feature\Accounting;

use App\Accounting\ExchangeRates;
use App\Metadata\DocStatus;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\FiscalYear;
use App\Models\GlEntry;
use Illuminate\Validation\ValidationException;

class JournalEntryTest extends AccountingTestCase
{
    public function test_submitting_posts_a_balanced_entry_to_the_ledger(): void
    {
        $entry = $this->journal([['5300', '1500000', '0'], ['1110', '0', '1500000']], ['user_remark' => 'October rent']);
        $this->assertSame('1500000.000', $entry->total_debit);
        $this->assertStringStartsWith('JV-'.now()->year.'-', $entry->name);

        app(DocumentService::class)->submit($entry, $this->admin);

        $gl = GlEntry::query()->where(['voucher_type' => 'journal_entry', 'voucher_id' => $entry->id])->orderBy('id')->get();
        $this->assertCount(2, $gl);
        $this->assertSame(['1500000.000', '0.000'], [$gl[0]->debit, $gl[1]->debit]);
        $this->assertSame($this->account('5300')->id, $gl[0]->account_id);
        $this->assertSame($this->company->default_cost_center_id, $gl[0]->cost_center_id);
        $this->assertSame('October rent', $gl[0]->remarks);
    }

    public function test_cancelling_reverses_and_keeps_everything(): void
    {
        $entry = app(DocumentService::class)->submit($this->journal([['5300', '1000', '0'], ['1110', '0', '1000']]), $this->admin);

        app(DocumentService::class)->cancel($entry, $this->admin);

        $gl = GlEntry::query()->where(['voucher_type' => 'journal_entry', 'voucher_id' => $entry->id])->get();
        $this->assertCount(4, $gl, 'Two originals and two reversals; nothing deleted');
        $this->assertTrue($gl->every->is_cancelled);
        $this->assertSame('0.000', bcsub($gl->sum(fn ($e) => $e->debit), $gl->sum(fn ($e) => $e->credit), 3));
        $this->assertSame('0.000', number_format((float) GlEntry::query()->where('account_id', $this->account('1110')->id)->selectRaw('sum(debit) - sum(credit) as b')->value('b'), 3, '.', ''));
    }

    public function test_entries_must_balance_exactly_and_lines_must_be_clear(): void
    {
        $this->assertRefused(fn () => $this->journal([['5300', '1000', '0'], ['1110', '0', '999.999']]), 'accounts',
            'Total debit (1000.000) and total credit (999.999) must be equal; the difference is 0.001.');
        $this->assertRefused(fn () => $this->journal([['5300', '1000', '1000'], ['1110', '0', '1000']]), 'accounts.0.credit_in_account_currency',
            'Row 1: a line is either a debit or a credit, not both.');
        $this->assertRefused(fn () => $this->journal([['5300', '0', '0'], ['1110', '0', '1000']]), 'accounts.0.debit_in_account_currency',
            'Row 1: enter a debit or a credit amount.');
        $this->assertRefused(fn () => $this->journal([['5000', '1000', '0'], ['1110', '0', '1000']]), 'accounts.0.account_id',
            'Row 1: 5000 · Expenses is a group; choose an account inside it.');
        $this->assertRefused(fn () => $this->journal([['1110', '1000', '0']]), 'accounts', 'A journal entry needs at least two lines');
        $this->assertRefused(fn () => $this->journal([['5300', '1e3', '0'], ['1110', '0', '1000']]), 'accounts.0.debit_in_account_currency', 'Debit');
        $this->assertRefused(fn () => $this->journal([['5300', '1000', '0'], ['1110', '0', '1000 ']]), 'accounts.1.credit_in_account_currency', 'Credit');
    }

    public function test_foreign_currency_accounts_convert_at_the_companys_daily_rate(): void
    {
        $usdBank = Account::query()->create(['company_id' => $this->company->id, 'account_number' => '1122', 'account_name' => 'Bank USD',
            'parent_account_id' => $this->account('1120')->id, 'root_type' => 'Asset', 'account_type' => 'Bank', 'account_currency_id' => $this->currencyId('USD')]);
        $rates = DocType::named('currency_exchange');
        app(DocumentService::class)->create($rates, ['rate_date' => now()->subDays(2)->toDateString(), 'from_currency_id' => $this->currencyId('USD'), 'to_currency_id' => $this->currencyId('IQD'), 'exchange_rate' => '1470'], $this->admin);

        $entry = app(DocumentService::class)->create(DocType::named('journal_entry'), ['accounts' => [
            ['account_id' => $usdBank->id, 'debit_in_account_currency' => '100.50'],
            ['account_id' => $this->account('1110')->id, 'credit_in_account_currency' => '147735'],
        ]], $this->admin);

        $rows = app(DocumentService::class)->rows($entry, 'accounts');
        $this->assertSame('1470', rtrim(rtrim((string) $rows[0]->exchange_rate, '0'), '.'), 'The latest earlier rate is used');
        $this->assertSame('147735.000', $rows[0]->debit);
        $this->assertSame('147735.000', $entry->total_debit);

        app(DocumentService::class)->submit($entry, $this->admin);
        $gl = GlEntry::query()->where(['voucher_id' => $entry->id, 'account_id' => $usdBank->id])->sole();
        $this->assertSame('100.500', $gl->debit_in_account_currency);
        $this->assertSame($this->currencyId('USD'), $gl->account_currency_id);
    }

    public function test_exchange_rates_fall_back_to_an_earlier_day_and_say_so(): void
    {
        $rates = app(ExchangeRates::class);
        app(DocumentService::class)->create(DocType::named('currency_exchange'), ['rate_date' => now()->subDay()->toDateString(), 'from_currency_id' => $this->currencyId('USD'), 'to_currency_id' => $this->currencyId('IQD'), 'exchange_rate' => '1470'], $this->admin);

        $this->assertSame(['rate' => '1470', 'date' => now()->subDay()->toDateString(), 'stale' => true], $rates->rate($this->company->id, $this->currencyId('USD'), $this->currencyId('IQD'), now()));
        $this->assertSame('0.000680272', $rates->rate($this->company->id, $this->currencyId('IQD'), $this->currencyId('USD'), now())['rate'], 'The inverse works too');
        $this->assertSame('146.999', ExchangeRates::convert('0.1', '1469.99'));

        try {
            $rates->rate($this->company->id, $this->currencyId('USD'), $this->currencyId('IQD'), now()->subMonth());
            $this->fail('Expected a missing-rate error.');
        } catch (ValidationException $e) {
            $this->assertStringStartsWith('There is no exchange rate from USD to IQD on or before', $e->errors()['exchange_rate'][0]);
        }
    }

    public function test_no_posting_without_an_open_fiscal_year_and_no_cancelling_in_a_closed_one(): void
    {
        $entry = app(DocumentService::class)->submit($this->journal([['5300', '1000', '0'], ['1110', '0', '1000']]), $this->admin);
        FiscalYear::query()->where('company_id', $this->company->id)->update(['is_closed' => true]);

        $this->assertRefused(fn () => app(DocumentService::class)->cancel($entry, $this->admin), 'posting_date',
            'Fiscal year '.now()->year.' is closed, so documents dated in it can\'t be cancelled.');
        $this->assertSame(DocStatus::Submitted, $entry->fresh()->docstatus);

        $next = $this->journal([['5300', '1000', '0'], ['1110', '0', '1000']]);
        $this->assertRefused(fn () => app(DocumentService::class)->submit($next, $this->admin), 'posting_date', 'Fiscal year '.now()->year.' is closed, so nothing can be posted');

        // Ledger entries reference their fiscal year, so years with entries can't be deleted; use a year without one.
        $future = $this->journal([['5300', '1000', '0'], ['1110', '0', '1000']], ['posting_date' => (now()->year + 2).'-03-01']);
        $this->assertRefused(fn () => app(DocumentService::class)->submit($future, $this->admin), 'posting_date', 'No fiscal year covers');
    }

    private function assertRefused(callable $call, string $key, string $startsWith): void
    {
        try {
            $call();
            $this->fail("Expected: {$startsWith}");
        } catch (ValidationException $e) {
            $this->assertStringStartsWith($startsWith, $e->errors()[$key][0] ?? json_encode($e->errors()));
        }
    }
}
