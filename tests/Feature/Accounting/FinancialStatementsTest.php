<?php

namespace Tests\Feature\Accounting;

use App\Accounting\AccountingSetup;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\Company;
use App\Models\DocType;
use App\Models\FiscalYear;
use App\Reports\Accounting\BalanceSheetReport;
use App\Reports\Accounting\IncomeStatementReport;
use App\Reports\ReportResult;
use Inertia\Testing\AssertableInertia as Assert;

class FinancialStatementsTest extends AccountingTestCase
{
    private DocumentService $documents;

    private int $y;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->y = now()->year;
        $this->postEntry('01-05', [['1110', '10000000', '0'], ['3900', '0', '10000000']]); // owners put in 10,000,000
        $this->postEntry('02-10', [['1110', '4000000', '0'], ['4100', '0', '4000000']]);   // sales
        $this->postEntry('03-01', [['5300', '1500000', '0'], ['1110', '0', '1500000']]);   // rent
    }

    public function test_the_balance_sheet_balances_with_the_unclosed_profit_on_its_own_line(): void
    {
        $result = $this->bs(['level' => 'all']);
        $rows = collect($result->rows)->keyBy('account');

        $this->assertSame('12500000.000', $rows['1110 · Cash']['amount']);
        $this->assertSame('12500000.000', $rows['Total assets']['amount']);
        $this->assertSame('10000000.000', $rows['3900 · Opening Balance Equity']['amount'], 'Equity is shown as a positive credit');
        $this->assertSame('2500000.000', $rows['Profit or loss not yet closed']['amount']);
        $this->assertSame('12500000.000', $result->totals['amount'], 'Liabilities and equity equal assets');
        $this->assertSame([], $result->notes);
    }

    public function test_the_detail_level_hides_deeper_accounts(): void
    {
        $rows = collect($this->bs(['level' => '1'])->rows)->pluck('account');

        $this->assertTrue($rows->contains('1000 · Assets'));
        $this->assertFalse($rows->contains('1100 · Current Assets'));
        $this->assertFalse($rows->contains('1110 · Cash'));
    }

    public function test_the_income_statement_shows_income_expenses_and_net_profit(): void
    {
        $result = $this->is(['level' => 'all']);
        $rows = collect($result->rows)->keyBy('account');

        $this->assertSame('4000000.000', $rows['4100 · Sales']['amount']);
        $this->assertSame('4000000.000', $rows['Total income']['amount']);
        $this->assertSame('1500000.000', $rows['5300 · Rent']['amount']);
        $this->assertSame('2500000.000', $result->totals['amount']);
    }

    public function test_a_closed_year_still_shows_its_income_statement_and_compares_with_the_year_before(): void
    {
        $last = $this->y - 1;
        $year = FiscalYear::query()->create(['company_id' => $this->company->id, 'year_name' => (string) $last, 'year_start_date' => "{$last}-01-01", 'year_end_date' => "{$last}-12-31"]);
        $this->documents->submit($this->journal([['1110', '900000', '0'], ['4100', '0', '900000']], ['posting_date' => "{$last}-07-01"]), $this->admin);
        $this->documents->submit($this->documents->create(DocType::named('year_closing'), ['company_id' => $this->company->id, 'fiscal_year_id' => $year->id], $this->admin), $this->admin);

        $lastYear = $this->is(['from_date' => "{$last}-01-01", 'to_date' => "{$last}-12-31"]);
        $this->assertSame('900000.000', $lastYear->totals['amount'], 'The closing entry is left out');

        $compared = $this->is(['compare' => true]);
        $this->assertSame(['2500000.000', '900000.000'], [$compared->totals['amount'], $compared->totals['previous']]);
        $this->assertSame("{$last}-01-01 – {$last}-12-31", $compared->columns[2]['label']);

        $bs = $this->bs(['to_date' => "{$this->y}-12-31", 'compare' => true, 'level' => 'all']);
        $rows = collect($bs->rows)->keyBy('account');
        $this->assertSame('900000.000', $rows['3300 · Retained Earnings']['amount'], 'Last year\'s profit sits in retained earnings');
        $this->assertSame('900000.000', $rows['3300 · Retained Earnings']['previous']);
        $this->assertSame($rows['Total assets']['previous'], $bs->totals['previous']);
    }

    public function test_a_usd_company_shows_its_statements_in_iqd_at_its_own_rate(): void
    {
        $usd = Company::query()->create(['name' => 'Dollar Co', 'abbreviation' => 'DC', 'default_currency_id' => $this->currencyId('USD')]);
        app(AccountingSetup::class)->forCompany($usd);
        $this->documents->create(DocType::named('currency_exchange'), ['rate_date' => "{$this->y}-01-01", 'from_currency_id' => $this->currencyId('USD'), 'to_currency_id' => $this->currencyId('IQD'), 'exchange_rate' => '1470', 'company_id' => $usd->id], $this->admin);
        $acc = fn (string $n) => Account::query()->where(['company_id' => $usd->id, 'account_number' => $n])->value('id');
        $entry = $this->documents->create(DocType::named('journal_entry'), ['company_id' => $usd->id, 'posting_date' => "{$this->y}-02-01", 'accounts' => [
            ['account_id' => $acc('1110'), 'debit_in_account_currency' => '1000.50'], ['account_id' => $acc('4100'), 'credit_in_account_currency' => '1000.50'],
        ]], $this->admin);
        $this->documents->submit($entry, $this->admin);

        $report = app(BalanceSheetReport::class);
        $result = $report->run(['company_id' => $usd->id, 'to_date' => "{$this->y}-06-30", 'level' => 'all', 'currency_id' => $this->currencyId('IQD')] + $report->defaults($this->admin), $this->admin);

        $this->assertSame('IQD', $result->currency);
        $this->assertSame(0, $result->decimals);
        $this->assertSame('1470735.000', collect($result->rows)->keyBy('account')['1110 · Cash']['amount']);
        $this->assertStringContainsString('at 1 USD = 1470 IQD, your rate of '.$this->y.'-01-01', $result->notes[0]);
        $this->assertStringContainsString('the latest earlier rate is used', $result->notes[0]);

        $typed = $report->run(['company_id' => $usd->id, 'to_date' => "{$this->y}-06-30", 'currency_id' => $this->currencyId('IQD'), 'conversion_rate' => '1500'] + $report->defaults($this->admin), $this->admin);
        $this->assertSame('1500750.000', $typed->totals['amount']);
    }

    public function test_the_statements_open_on_screen_and_print_in_another_language(): void
    {
        $balanceSheet = $this->screenCells('balance-sheet');
        $this->assertContains('Total assets', $balanceSheet);
        $this->assertContains('12,500,000', $balanceSheet);
        $incomeStatement = $this->screenCells('income-statement');
        $this->assertContains('Net profit (loss)', $incomeStatement);
        $this->assertContains('2,500,000', $incomeStatement);

        $pdf = $this->get('http://acme.zanix.test/next/reports/income-statement/export/pdf?locale=ar')->assertOk()->assertDownload()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->streamedContent());
        $this->assertSame('en', app()->getLocale(), 'The screen language comes back after printing');
    }

    private function postEntry(string $monthDay, array $lines): void
    {
        $this->documents->submit($this->journal($lines, ['posting_date' => "{$this->y}-{$monthDay}"]), $this->admin);
    }

    private function bs(array $filters = []): ReportResult
    {
        $report = app(BalanceSheetReport::class);

        return $report->run($filters + ['to_date' => "{$this->y}-06-30"] + $report->defaults($this->admin), $this->admin);
    }

    private function is(array $filters = []): ReportResult
    {
        $report = app(IncomeStatementReport::class);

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
