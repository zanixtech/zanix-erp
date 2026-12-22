<?php

namespace Tests\Feature\Accounting;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\FiscalYear;
use App\Models\GlEntry;
use App\Navigation\Screens;
use App\Permissions\UserManager;
use App\Reports\Accounting\GeneralLedgerReport;
use App\Reports\Accounting\TrialBalanceReport;
use App\Reports\ReportExporter;
use App\Reports\ReportResult;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

class ReportsTest extends AccountingTestCase
{
    private DocumentService $documents;

    private int $y;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->y = now()->year;
    }

    public function test_the_general_ledger_shows_opening_running_and_closing_balances(): void
    {
        $this->postEntry('01-10', [['1110', '1000000', '0'], ['4100', '0', '1000000']]);
        $this->postEntry('03-05', [['5300', '300000', '0'], ['1110', '0', '300000']]);
        $this->postEntry('03-20', [['5400', '50000', '0'], ['1110', '0', '50000']]);
        $cancelled = $this->postEntry('03-25', [['5500', '999', '0'], ['1110', '0', '999']]);
        $this->documents->cancel($cancelled, $this->admin);

        $result = $this->gl(['account_id' => $this->account('1110')->id, 'from_date' => "{$this->y}-03-01", 'to_date' => "{$this->y}-03-31"]);

        $this->assertSame('1000000.000', $result->rows[0]['balance'], 'Opening balance before March');
        $this->assertSame(['650000.000', '700000.000'], [$result->rows[2]['balance'], $result->rows[1]['balance']]);
        $this->assertCount(4, $result->rows, 'Opening, two entries, closing; the cancelled entry and its reversal are left out');
        $this->assertSame('650000.000', collect($result->rows)->last()['balance']);
        $this->assertSame('350000.000', $result->totals['credit']);
        $this->assertStringStartsWith('JV-', $result->rows[1]['voucher']);
        $this->assertStringContainsString('/d/journal_entry/', $result->rows[1]['_url']);
    }

    public function test_the_general_ledger_shows_a_party_type_or_one_party(): void
    {
        $group = ['customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')];
        $customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-1', 'phone' => self::uniquePhone(), 'customer_name' => 'Ahmad Store'] + $group, $this->admin);
        $other = $this->documents->create(DocType::named('customer'), ['name' => 'C-2', 'phone' => self::uniquePhone(), 'customer_name' => 'Other Store'] + $group, $this->admin);
        $supplier = $this->documents->create(DocType::named('supplier'), ['name' => 'S-1', 'supplier_name' => 'Fan Factory',
            'supplier_group_id' => DB::table('supplier_groups')->where('supplier_group_name', 'Local')->value('id')], $this->admin);
        $party = fn ($entry, string $type, int $id) => GlEntry::query()->where(['voucher_type' => 'journal_entry', 'voucher_id' => $entry->getKey(), 'account_id' => $this->account('1110')->id])
            ->update(['party_type' => $type, 'party_id' => $id]);
        $party($this->postEntry('01-10', [['1110', '1000', '0'], ['4100', '0', '1000']]), 'customer', $customer->getKey());
        $party($this->postEntry('01-11', [['1110', '0', '400'], ['5300', '400', '0']]), 'supplier', $supplier->getKey());

        $customers = $this->gl(['party_type' => 'customer']);
        $this->assertCount(3, $customers->rows, 'Opening, the customer\'s line, closing');
        $this->assertSame(['Customer', 'Ahmad Store', '1000.000'], [$customers->rows[1]['party_type'], $customers->rows[1]['party'], $customers->rows[1]['debit']]);
        $this->assertSame('1000.000', $customers->totals['debit']);

        $this->assertCount(3, $this->gl(['party_type' => 'customer', 'customer_id' => $customer->getKey()])->rows);
        $this->assertCount(2, $this->gl(['party_type' => 'customer', 'customer_id' => $other->getKey()])->rows, 'Another customer: no lines');
        $this->assertSame('Fan Factory', $this->gl(['party_type' => 'supplier', 'supplier_id' => $supplier->getKey()])->rows[1]['party']);
        $this->assertSame('Fan Factory', $this->gl(['party_type' => 'supplier', 'customer_id' => $customer->getKey()])->rows[1]['party'], 'A customer picked before switching to suppliers is ignored: every supplier');
    }

    public function test_the_general_ledger_is_listed_under_accounting(): void
    {
        $screen = collect(Screens::app($this->admin))->firstWhere('key', 'report:general-ledger');
        $this->assertSame('accounting', $screen->module);
        $this->assertSame('reports', collect(Screens::app($this->admin))->firstWhere('key', 'report:trial-balance')->module, 'Other reports stay under Reports');
    }

    public function test_a_group_account_includes_every_account_inside_it(): void
    {
        $this->postEntry('02-01', [['5300', '300000', '0'], ['1110', '0', '300000']]);
        $this->postEntry('02-02', [['5400', '50000', '0'], ['1110', '0', '50000']]);

        $result = $this->gl(['account_id' => $this->account('5000')->id]);

        $this->assertSame('350000.000', $result->totals['debit']);
        $this->assertSame('350000.000', collect($result->rows)->last()['balance']);
    }

    public function test_the_screen_shows_at_most_the_limit_but_exports_everything(): void
    {
        foreach (range(1, 3) as $d) {
            $this->postEntry('04-0'.$d, [['5300', '100', '0'], ['1110', '0', '100']]);
        }
        $report = app(GeneralLedgerReport::class);
        $filters = $report->defaults($this->admin);

        $screen = $report->run($filters, $this->admin, limit: 4);
        $this->assertCount(5, $screen->rows, 'Opening plus the first four of six lines; no closing row when cut short');
        $this->assertStringContainsString('Showing the first 4 of 6 entries', $screen->notes[0]);
        $this->assertSame('300.000', $screen->totals['debit'], 'Totals cover every entry');

        $this->assertCount(8, $report->export($filters, $this->admin)->rows);
    }

    public function test_the_trial_balance_rolls_up_and_balances(): void
    {
        $this->postEntry('01-10', [['1110', '1000000', '0'], ['4100', '0', '1000000']]);
        $this->postEntry('02-10', [['5300', '300000', '0'], ['1110', '0', '300000']]);

        $result = $this->tb();
        $rows = collect($result->rows)->keyBy('account');

        $this->assertSame('700000.000', $rows['1110 · Cash']['closing_debit']);
        $this->assertSame('700000.000', $rows['1000 · Assets']['closing_debit'], 'Groups carry their children');
        $this->assertSame('1000000.000', $rows['4100 · Sales']['closing_credit']);
        $this->assertSame(1, $rows['1100 · Current Assets']['_indent']);
        $this->assertFalse($rows->has('5400 · Utilities'), 'Accounts with nothing are hidden by default');
        $this->assertSame($result->totals['debit'], $result->totals['credit']);
        $this->assertSame($result->totals['closing_debit'], $result->totals['closing_credit']);
        $this->assertSame('1300000.000', $result->totals['debit']);
        $this->assertSame([], $result->notes);

        $this->assertTrue(collect($this->tb(['show_zero' => true])->rows)->contains('account', '5400 · Utilities'));
    }

    public function test_income_and_expenses_open_at_zero_in_a_new_year(): void
    {
        $last = $this->y - 1;
        $year = FiscalYear::query()->create(['company_id' => $this->company->id, 'year_name' => (string) $last, 'year_start_date' => "{$last}-01-01", 'year_end_date' => "{$last}-12-31"]);
        $this->documents->submit($this->journal([['1110', '500000', '0'], ['4100', '0', '500000']], ['posting_date' => "{$last}-06-01"]), $this->admin);

        // Last year not closed yet: its result is shown on its own line so the columns balance.
        $open = $this->tb();
        $rows = collect($open->rows)->keyBy('account');
        $this->assertSame('500000.000', $rows['1110 · Cash']['opening_debit']);
        $this->assertFalse($rows->has('4100 · Sales'), 'Sales open at zero in the new year');
        $this->assertSame('500000.000', $rows['Result of earlier years not yet closed']['opening_credit']);
        $this->assertSame($open->totals['opening_debit'], $open->totals['opening_credit']);

        // Closed: the result sits in retained earnings.
        $closing = $this->documents->create(DocType::named('year_closing'), ['company_id' => $this->company->id, 'fiscal_year_id' => $year->id], $this->admin);
        $this->documents->submit($closing, $this->admin);
        $rows = collect($this->tb()->rows)->keyBy('account');
        $this->assertSame('500000.000', $rows['3300 · Retained Earnings']['opening_credit']);
        $this->assertFalse($rows->has('Result of earlier years not yet closed'));

        // Last year's own trial balance still shows its sales, unless the closing entry is included.
        $lastYear = ['fiscal_year_id' => $year->id, 'from_date' => "{$last}-01-01", 'to_date' => "{$last}-12-31"];
        $this->assertSame('500000.000', collect($this->tb($lastYear)->rows)->keyBy('account')['4100 · Sales']['closing_credit']);
        $sales = collect($this->tb($lastYear + ['include_closing' => true])->rows)->keyBy('account')['4100 · Sales'];
        $this->assertNull($sales['closing_credit'], 'With the closing entry, sales close at zero');
        $this->assertSame('500000.000', $sales['debit']);
    }

    public function test_the_page_shows_the_report_and_exports_csv_and_pdf(): void
    {
        $this->postEntry('01-10', [['1110', '1234567.891', '0'], ['4100', '0', '1234567.891']]);

        $this->withoutVite();
        $this->get('http://acme.zanix.test/next/reports/trial-balance')->assertOk()->assertInertia(fn (Assert $page) => $page->where('report.label', 'Trial Balance')->etc());
        $cells = $this->screenCells('trial-balance');
        $this->assertContains('1,234,567.891', $cells, 'Never rounded on the page, though IQD has no decimals');
        $this->assertNotContains('1,234,568', $cells);
        $this->assertContains('1110 · Cash', $cells);

        $result = app(TrialBalanceReport::class)->export(app(TrialBalanceReport::class)->defaults($this->admin), $this->admin);
        $csv = app(ReportExporter::class)->csv($result);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('1234567.891', $csv, 'CSV keeps the exact amount');
        $this->assertStringContainsString('"    1110 · Cash"', $csv, 'and shows the tree by indenting');

        $this->assertStringStartsWith('%PDF', app(ReportExporter::class)->pdf(app(TrialBalanceReport::class), $result, 'ar'));
    }

    public function test_people_who_cannot_read_accounts_get_no_reports(): void
    {
        $clerk = app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']);
        $this->actingAs($clerk);

        $this->withoutVite();
        $this->get('http://acme.zanix.test/next')->assertOk()->assertInertia(function (Assert $page) {
            $urls = collect($page->toArray()['props']['sidebar'])->pluck('items')->flatten(1)->pluck('url');
            $this->assertFalse($urls->contains(fn ($url) => str_contains((string) $url, '/reports/')), 'No reports in the sidebar');
        });
        $this->get('http://acme.zanix.test/next/reports/general-ledger')->assertNotFound();
    }

    private function postEntry(string $monthDay, array $lines)
    {
        return $this->documents->submit($this->journal($lines, ['posting_date' => "{$this->y}-{$monthDay}"]), $this->admin);
    }

    private function gl(array $filters = []): ReportResult
    {
        $report = app(GeneralLedgerReport::class);

        return $report->run($filters + $report->defaults($this->admin), $this->admin);
    }

    private function tb(array $filters = []): ReportResult
    {
        $report = app(TrialBalanceReport::class);

        return $report->run($filters + $report->defaults($this->admin), $this->admin);
    }

    /** @return list<string> every cell the React report screen shows, totals included */
    private function screenCells(string $report): array
    {
        $this->withoutVite();
        $result = null;
        $this->get('http://acme.zanix.test/next/reports/'.$report)->assertOk()->assertInertia(function (Assert $page) use (&$result) {
            $result = $page->toArray()['props']['result'];
        });
        $this->assertNotNull($result, 'The report runs with its default filters');

        return array_map(fn ($cell) => trim((string) $cell), array_merge(...array_column($result['rows'], 'cells'), ...[$result['totals'] ?? []]));
    }
}
