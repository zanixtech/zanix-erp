<?php

namespace Tests\Feature\Accounting;

use App\Accounting\AccountingSetup;
use App\Accounting\Statements\StatementEngine;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\Company;
use App\Models\DocType;
use App\Reports\Accounting\IraqiStatementsReport;

class IraqiStatementsTest extends AccountingTestCase
{
    private Company $iraqi;

    private int $y;

    protected function setUp(): void
    {
        parent::setUp();

        $this->y = now()->year;
        $this->iraqi = Company::query()->create(['name' => 'Jaff Iraq', 'abbreviation' => 'JI', 'default_currency_id' => $this->currencyId('IQD')]);
        app(AccountingSetup::class)->forCompany($this->iraqi, 'iraqi_unified');

        $cash = '1343';
        $this->book('01-02', [[$cash, '100000000', '0'], [$this->leaf('2611'), '0', '100000000']]);       // capital paid in
        $this->book('01-05', [[$this->leaf('111'), '20000000', '0'], [$cash, '0', '20000000']]);       // equipment bought for cash
        $this->book('01-10', [['13171', '30000000', '0'], [$cash, '0', '30000000']]);                    // goods bought for cash
        $this->book('01-12', [['13171', '10000000', '0'], ['23214', '0', '10000000']]);                  // goods bought on credit
        $this->book('02-01', [[$cash, '25000000', '0'], ['4211', '0', '25000000']]);                     // cash sales
        $this->book('02-03', [['13214', '15000000', '0'], ['4211', '0', '15000000']]);                   // credit sales
        $this->book('02-04', [['3641', '24000000', '0'], ['13171', '0', '24000000']]);                   // cost of what was sold
        $this->book('02-10', [[$this->leaf('31'), '3000000', '0'], [$cash, '0', '3000000']]);           // wages paid
        $this->book('03-01', [[$cash, '9000000', '0'], ['13214', '0', '9000000']]);                      // customers pay
        $this->book('03-05', [['23214', '6000000', '0'], [$cash, '0', '6000000']]);                      // supplier paid
    }

    public function test_the_statements_pass_their_own_checks(): void
    {
        $engine = new StatementEngine;
        [$from, $to] = ["{$this->y}-01-01", "{$this->y}-12-31"];

        $bs = $engine->compute($this->iraqi, 'BS', $from, $to);
        $this->assertSame('0.000', $bs['CHK'], 'Assets = liabilities and equity');
        $this->assertSame('13000000.000', $bs['E269'], 'Unclosed profit: 40M sales − 24M cost − 3M wages');

        $condensed = $engine->compute($this->iraqi, 'IS_CONDENSED', $from, $to);
        $this->assertSame(['40000000.000', '24000000.000', '13000000.000', '0.000'], [$condensed['REV'], $condensed['COGS'], $condensed['PAT'], $condensed['CHK']]);

        $direct = $engine->compute($this->iraqi, 'CF_DIRECT', $from, $to);
        $indirect = $engine->compute($this->iraqi, 'CF_INDIRECT', $from, $to);
        $this->assertSame(['0.000', '0.000'], [$direct['CHK'], $direct['UNCL']], 'Cash reconciles, nothing unclassified');
        $this->assertSame(['0.000', '0.000'], [$indirect['CHK'], $indirect['UNCL']]);
        $this->assertSame($direct['NOP'], $indirect['NOP'], 'Direct and indirect operating cash flows agree');
        $this->assertSame('75000000.000', $direct['CASH_C'], 'Closing cash');
        $this->assertSame('100000000.000', $direct['NFIN'], 'Capital is a financing inflow');
        $this->assertSame('-20000000.000', $direct['NINV'], 'Equipment is an investing outflow');
    }

    public function test_the_equity_statement_moves_from_opening_to_closing(): void
    {
        $matrix = (new StatementEngine)->equity($this->iraqi, "{$this->y}-01-01", "{$this->y}-12-31");

        $this->assertSame('100000000.000', $matrix['R2611']['CAP'], 'Capital paid in');
        $this->assertSame('100000000.000', $matrix['R2611']['CLOSE']);
        $this->assertSame('0.000', $matrix['R2611']['UNCLASSIFIED']);
    }

    public function test_the_report_shows_the_official_layout_in_arabic_with_a_comparison(): void
    {
        $report = app(IraqiStatementsReport::class);
        $result = $report->run(['company_id' => $this->iraqi->id, 'statement' => 'BS', 'from_date' => "{$this->y}-01-01", 'to_date' => "{$this->y}-12-31", 'compare' => true]
            + $report->defaults($this->admin), $this->admin);

        $rows = collect($result->rows)->keyBy('account');
        $this->assertSame('مجموع الأصول', $rows['مجموع الأصول']['account']);
        $this->assertSame('117000000.000', $rows['مجموع الأصول']['amount'], 'Cash 75M + equipment 20M + goods 16M + customers 6M');
        $this->assertSame('0.000', $rows['مجموع الأصول']['previous'], 'Nothing at the end of last year');
        $this->assertSame([], $result->notes, 'Every check is zero');
        $this->assertCount(4, $result->columns);

        $soce = $report->run(['company_id' => $this->iraqi->id, 'statement' => 'SOCE', 'from_date' => "{$this->y}-01-01", 'to_date' => "{$this->y}-12-31"] + $report->defaults($this->admin), $this->admin);
        $this->assertSame('الرصيد كما في 12/31', collect($soce->columns)->last()['label']);
    }

    public function test_a_company_on_another_chart_is_told(): void
    {
        $report = app(IraqiStatementsReport::class);
        $result = $report->run($report->defaults($this->admin), $this->admin);

        $this->assertStringContainsString('doesn\'t use the Iraqi chart', $result->notes[0]);
    }

    /** @param list<array{0: string, 1: string, 2: string}> $lines account number, debit, credit */
    private function book(string $monthDay, array $lines): void
    {
        $find = fn (string $n) => Account::query()->where(['company_id' => $this->iraqi->id, 'account_number' => $n])->value('id');
        $rows = array_map(fn ($l) => [
            'account_id' => $find($l[0]),
            'debit_in_account_currency' => $l[1],
            'credit_in_account_currency' => $l[2],
        ], $lines);
        $documents = app(DocumentService::class);
        $entry = $documents->create(DocType::named('journal_entry'), ['company_id' => $this->iraqi->id, 'posting_date' => "{$this->y}-{$monthDay}", 'accounts' => $rows], $this->admin);
        $documents->submit($entry, $this->admin);
    }

    /** The first postable account under a code. */
    private function leaf(string $prefix): string
    {
        return Account::query()->where(['company_id' => $this->iraqi->id, 'is_group' => false])->where('account_number', 'like', $prefix.'%')->orderBy('account_number')->value('account_number');
    }
}
