<?php

namespace Tests\Feature\Accounting;

use App\Accounting\AccountingSetup;
use App\Metadata\DocStatus;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\GlEntry;
use App\Models\Partner;
use App\Models\SecurityEvent;
use App\Notifications\YearClosingDue;
use App\Permissions\SecurityLog;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

class YearClosingTest extends AccountingTestCase
{
    private FiscalYear $lastYear;

    private DocumentService $documents;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $y = now()->year - 1;
        $this->lastYear = FiscalYear::query()->create(['company_id' => $this->company->id, 'year_name' => (string) $y, 'year_start_date' => "{$y}-01-01", 'year_end_date' => "{$y}-12-31"]);
    }

    public function test_closing_moves_the_profit_to_retained_earnings_and_closes_the_year(): void
    {
        $this->postEntry([['1110', '5000000', '0'], ['4100', '0', '5000000']]);   // sales 5,000,000
        $this->postEntry([['5300', '1200000', '0'], ['1110', '0', '1200000']]);   // rent 1,200,000

        $closing = $this->close();

        $this->assertSame('3800000.000', $closing->net_profit);
        $this->assertSame($this->lastYear->year_end_date->toDateString(), $closing->posting_date->toDateString());
        $this->assertTrue($this->lastYear->refresh()->is_closed);
        $this->assertSame('0.000', $this->balance('4100'), 'Income is brought to zero');
        $this->assertSame('0.000', $this->balance('5300'), 'Expenses are brought to zero');
        $this->assertSame('-3800000.000', $this->balance('3300'), 'The profit is a credit on retained earnings');
        $this->assertSame('3800000.000', $this->balance('1110'), 'Cash is untouched');
        $this->assertTrue(SecurityEvent::query()->where('event', SecurityLog::FISCAL_YEAR_CLOSED)->exists());
        $this->assertStringStartsWith('YC-', $closing->name);
        $this->assertSame($this->account('3300')->id, (int) $closing->closing_account_id, 'The document shows where the profit went');
    }

    public function test_a_loss_is_a_debit_on_retained_earnings(): void
    {
        $this->postEntry([['5300', '700000', '0'], ['1110', '0', '700000']]);

        $this->assertSame('-700000.000', $this->close()->net_profit);
        $this->assertSame('700000.000', $this->balance('3300'));
    }

    public function test_posting_into_a_closed_year_names_the_open_year_and_how_to_reopen(): void
    {
        $this->close();
        $year = now()->year;

        $late = $this->journal([['5300', '1000', '0'], ['1110', '0', '1000']], ['posting_date' => $this->lastYear->year_end_date->toDateString()]);
        try {
            $this->documents->submit($late, $this->admin);
            $this->fail('Posting into a closed year must be refused');
        } catch (ValidationException $e) {
            $message = $e->errors()['posting_date'][0];
            $this->assertStringContainsString("Fiscal year {$this->lastYear->year_name} is closed, so nothing can be posted on {$this->lastYear->year_end_date->toDateString()}.", $message);
            $this->assertStringContainsString("Date the correction in the open year, {$year} ({$year}-01-01 to {$year}-12-31).", $message);
            $this->assertStringContainsString('an administrator can reopen the year by cancelling its Year Closing', $message);
        }
    }

    public function test_reopening_reverses_the_closing_entry_and_closing_again_rebuilds_it(): void
    {
        $this->postEntry([['1110', '1000000', '0'], ['4100', '0', '1000000']]);
        $closing = $this->documents->cancel($this->close(), $this->admin);

        $this->assertFalse($this->lastYear->refresh()->is_closed, 'Cancelling the Year Closing reopens the year');
        $this->assertSame('-1000000.000', $this->balance('4100'), 'The closing entry is reversed');
        $this->assertSame('0.000', $this->balance('3300'));
        $this->assertTrue(SecurityEvent::query()->where('event', SecurityLog::FISCAL_YEAR_REOPENED)->exists(), 'Reopening is logged');

        // The mistake found later: a missing expense, now posted inside the reopened year.
        $this->postEntry([['5300', '250000', '0'], ['1110', '0', '250000']]);
        $again = $this->documents->submit($this->documents->amend($closing, $this->admin), $this->admin);

        $this->assertSame('750000.000', $again->net_profit);
        $this->assertSame('-750000.000', $this->balance('3300'), 'The new closing entry is built from the corrected ledger');
        $this->assertTrue($this->lastYear->refresh()->is_closed);
    }

    public function test_years_close_in_order_and_reopen_newest_first(): void
    {
        $y = now()->year - 2;
        $older = FiscalYear::query()->create(['company_id' => $this->company->id, 'year_name' => (string) $y, 'year_start_date' => "{$y}-01-01", 'year_end_date' => "{$y}-12-31"]);

        $this->assertRefused(fn () => $this->close(), 'fiscal_year_id', "Fiscal year {$y} is still open. Years are closed in order, so close {$y} first.");

        $first = $this->close($older);
        $this->close();
        $this->assertRefused(fn () => $this->documents->cancel($first, $this->admin), 'fiscal_year_id',
            "Fiscal year {$this->lastYear->year_name} is closed too. Years are reopened newest first, so reopen {$this->lastYear->year_name} first.");

        $current = FiscalYear::query()->where(['company_id' => $this->company->id, 'year_name' => (string) now()->year])->sole();
        $this->assertRefused(fn () => $this->close($current), 'fiscal_year_id', "Fiscal year {$current->year_name} ends on {$current->year_end_date->toDateString()}. Close it after that date.");
    }

    public function test_partners_split_the_profit_by_their_shares_exactly(): void
    {
        $aga = $this->partner('Aga', '60');
        $hunar = $this->partner('Hunar', '40');

        $this->assertSame('3110', Account::query()->find($aga->capital_account_id)->account_number, 'Capital accounts are created under the Capital group');
        $this->assertSame('3111', Account::query()->find($hunar->capital_account_id)->account_number);
        $this->assertSame('Aga - Withdrawals', Account::query()->find($aga->withdrawal_account_id)->account_name);
        $this->assertSame('3200', Account::query()->find($aga->withdrawal_account_id)->parent->account_number);

        $this->postEntry([['1110', '1000000.001', '0'], ['4100', '0', '1000000.001']]);
        $this->close(split: true);

        $this->assertSame('-600000.000', $this->balanceOf($aga->capital_account_id));
        $this->assertSame('-400000.001', $this->balanceOf($hunar->capital_account_id), 'The last partner takes what is left, so nothing is lost to rounding');
        $this->assertSame('0.000', $this->balance('3300'));
    }

    public function test_partner_shares_must_add_up_to_100(): void
    {
        $this->partner('Aga', '60');
        $this->assertRefused(fn () => $this->partner('Hunar', '50'), 'share_percent', 'With this share the partners would have 110%. The shares must add up to 100%; the other partners already have 60%.');

        $this->partner('Hunar', '30');
        $this->assertRefused(fn () => $this->close(split: true), 'split_among_partners', 'The partners\' shares add up to 90%, not 100%. Correct them under Accounting → Partner (Aga 60%, Hunar 30%).');
        $this->assertFalse($this->lastYear->refresh()->is_closed);
    }

    public function test_partners_withdrawals_are_closed_into_their_capital(): void
    {
        $aga = $this->partner('Aga', '100');
        $this->postEntry([['1110', '2000000', '0'], ['4100', '0', '2000000']]);
        $this->documents->submit($this->journal([['1110', '0', '300000'], [Account::query()->find($aga->withdrawal_account_id)->account_number, '300000', '0']],
            ['posting_date' => $this->lastYear->year_start_date->copy()->addMonths(8)->toDateString()]), $this->admin);

        $this->close(split: true);

        $this->assertSame('0.000', $this->balanceOf($aga->withdrawal_account_id), 'Withdrawals start the next year at zero');
        $this->assertSame('-1700000.000', $this->balanceOf($aga->capital_account_id), 'Capital = profit 2,000,000 minus withdrawals 300,000');
    }

    public function test_the_iraqi_chart_gets_a_withdrawals_group_and_losses_go_to_the_accumulated_deficit(): void
    {
        $iraqi = Company::query()->create(['name' => 'Jaff Iraq', 'abbreviation' => 'JI', 'default_currency_id' => $this->currencyId('IQD')]);
        app(AccountingSetup::class)->forCompany($iraqi, 'iraqi_unified');
        $find = fn (string $n) => Account::query()->where(['company_id' => $iraqi->id, 'account_number' => $n])->sole();
        $this->assertSame($find('2631')->id, $iraqi->refresh()->retained_earnings_account_id);

        $aga = $this->partner('Aga', '100', $iraqi);
        $capital = Account::query()->find($aga->capital_account_id);
        $withdrawals = Account::query()->find($aga->withdrawal_account_id);
        $this->assertSame('26116', $capital->account_number, 'Capital goes after 26111…26115 under 2611');
        $this->assertSame('265', $withdrawals->parent->account_number, 'A new group in the first free code under 26');
        $this->assertSame('Partners\' Withdrawals', $withdrawals->parent->account_name);
        $this->assertTrue($withdrawals->parent->is_group);
        $this->assertSame('2651', $withdrawals->account_number);

        $y = now()->year - 1;
        $year = FiscalYear::query()->create(['company_id' => $iraqi->id, 'year_name' => (string) $y, 'year_start_date' => "{$y}-01-01", 'year_end_date' => "{$y}-12-31"]);
        $rent = Account::query()->where(['company_id' => $iraqi->id, 'root_type' => 'Expense', 'is_group' => false])->orderBy('account_number')->first();
        $entry = $this->documents->create(DocType::named('journal_entry'), ['posting_date' => "{$y}-05-01", 'title' => 'Loss', 'company_id' => $iraqi->id, 'accounts' => [
            ['account_id' => $rent->id, 'debit_in_account_currency' => '400000'], ['account_id' => $find('1343')->id, 'credit_in_account_currency' => '400000'],
        ]], $this->admin);
        $this->documents->submit($entry, $this->admin);

        $closing = $this->documents->submit($this->documents->create(DocType::named('year_closing'), ['company_id' => $iraqi->id, 'fiscal_year_id' => $year->id], $this->admin), $this->admin);

        $this->assertSame($find('2632')->id, (int) $closing->closing_account_id, 'A loss goes to 2632 العجز المتراكم');
        $this->assertSame('400000.000', $this->balanceOf($find('2632')->id));
    }

    public function test_the_admin_is_reminded_once_when_a_year_has_ended(): void
    {
        Notification::fake();

        $this->artisan('zanix:accounting:remind-closing')->assertSuccessful();
        $this->artisan('zanix:accounting:remind-closing')->assertSuccessful();

        Notification::assertSentToTimes($this->admin, YearClosingDue::class, 1);
        $this->assertNotNull($this->lastYear->refresh()->closing_reminded_at);
    }

    private function postEntry(array $lines): Document
    {
        return $this->documents->submit($this->journal($lines, ['posting_date' => $this->lastYear->year_start_date->copy()->addMonths(5)->toDateString()]), $this->admin);
    }

    private function close(?FiscalYear $year = null, bool $split = false): Document
    {
        $closing = $this->documents->create(DocType::named('year_closing'), [
            'company_id' => $this->company->id, 'fiscal_year_id' => ($year ?? $this->lastYear)->id, 'split_among_partners' => $split,
        ], $this->admin);

        $closing = $this->documents->submit($closing, $this->admin);
        $this->assertSame(DocStatus::Submitted, $closing->docstatus);

        return $closing;
    }

    private function partner(string $name, string $share, ?Company $company = null): Partner
    {
        $doc = $this->documents->create(DocType::named('partner'), ['partner_name' => $name, 'share_percent' => $share, 'company_id' => ($company ?? $this->company)->id], $this->admin);

        return Partner::query()->findOrFail($doc->getKey());
    }

    private function balance(string $number): string
    {
        return $this->balanceOf($this->account($number)->id);
    }

    private function balanceOf(int $accountId): string
    {
        $row = GlEntry::query()->where(['account_id' => $accountId, 'is_cancelled' => false])->selectRaw('coalesce(sum(debit), 0) - coalesce(sum(credit), 0) as b')->first();

        return bcadd((string) $row->b, '0', 3);
    }

    private function assertRefused(callable $call, string $key, string $message): void
    {
        try {
            $call();
            $this->fail("Expected a refusal on {$key}");
        } catch (ValidationException $e) {
            $this->assertSame($message, $e->errors()[$key][0] ?? json_encode($e->errors()));
        }
    }
}
