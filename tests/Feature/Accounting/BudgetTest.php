<?php

namespace Tests\Feature\Accounting;

use App\Metadata\DocumentService;
use App\Models\CostCenter;
use App\Models\DocType;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Notices\NoticeDisplay;
use App\Reports\Accounting\BudgetVarianceReport;
use Illuminate\Validation\ValidationException;

class BudgetTest extends AccountingTestCase
{
    private DocumentService $documents;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
    }

    public function test_a_stop_budget_refuses_spending_over_the_limit_and_says_by_how_much(): void
    {
        $budget = $this->budget([['5300', '1000000']]);
        $this->assertSame('1000000.000', $budget->total_budget);
        $this->assertStringStartsWith('BUD-', $budget->name);

        $this->spend('5300', '800000');
        $over = $this->journal([['5300', '450000', '0'], ['1110', '0', '450000']]);

        try {
            $this->documents->submit($over, $this->admin);
            $this->fail('Over budget must be refused');
        } catch (ValidationException $e) {
            $this->assertSame("This entry takes 5300 · Rent in cost center Main - AT to 1,250,000 IQD, over its {$this->yearName()} budget of 1,000,000 by 250,000 (budget {$budget->name}). Reduce the amount, or ask whoever manages budgets to raise it.", $e->errors()['accounts'][0]);
        }

        $this->spend('5300', '200000'); // exactly up to the limit is fine
    }

    public function test_a_group_account_covers_every_account_inside_it(): void
    {
        $this->budget([['5000', '500000']]);
        $this->spend('5300', '300000');

        $this->expectException(ValidationException::class);
        $this->spend('5400', '250000');
    }

    public function test_a_warn_budget_saves_and_tells_the_user(): void
    {
        $this->budget([['5300', '100000']], 'Warn');

        $this->spend('5300', '150000');

        $this->assertContains(__('Over budget'), array_column(session(NoticeDisplay::SESSION_KEY, []), 'title'));
    }

    public function test_refunds_and_other_cost_centers_are_not_limited(): void
    {
        $this->budget([['5300', '100000']]);
        $this->spend('5300', '100000');

        $this->documents->submit($this->journal([['1110', '30000', '0'], ['5300', '0', '30000']]), $this->admin); // a refund lowers spending
        $this->spend('5300', '30000');

        $other = CostCenter::query()->create(['company_id' => $this->company->id, 'cost_center_name' => 'Erbil Branch', 'is_group' => false, 'is_enabled' => true]);
        $entry = $this->documents->create(DocType::named('journal_entry'), ['accounts' => [
            ['account_id' => $this->account('5300')->id, 'cost_center_id' => $other->id, 'debit_in_account_currency' => '900000'],
            ['account_id' => $this->account('1110')->id, 'credit_in_account_currency' => '900000'],
        ]], $this->admin);
        $this->documents->submit($entry, $this->admin);
        $this->assertTrue(true, 'Erbil Branch has no budget');
    }

    public function test_one_budget_per_cost_center_and_year_and_rows_must_be_clear(): void
    {
        $first = $this->budget([['5300', '100000']]);

        $second = $this->documents->create(DocType::named('budget'), $this->budgetData([['5400', '5000']]), $this->admin);
        try {
            $this->documents->submit($second, $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame("Budget {$first->name} already covers this cost center for this fiscal year. Cancel and amend it to change the amounts.", $e->errors()['cost_center_id'][0]);
        }

        try {
            $this->documents->create(DocType::named('budget'), $this->budgetData([['5300', '1'], ['5300', '2'], ['4100', '0']]), $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame('Row 2: 5300 · Rent is already in row 1. Put its whole budget on one row.', $e->errors()['accounts.1.account_id'][0]);
            $this->assertSame('Row 3: choose an expense account of this company.', $e->errors()['accounts.2.account_id'][0]);
            $this->assertSame('Row 3: the budget must be more than 0.', $e->errors()['accounts.2.budget_amount'][0]);
        }
    }

    public function test_budget_vs_actual_shows_spent_and_remaining(): void
    {
        $budget = $this->budget([['5300', '1000000'], ['5000', '3000000']]);
        $this->spend('5300', '250000');
        $this->spend('5400', '100000');

        $report = app(BudgetVarianceReport::class);
        $result = $report->run($report->defaults($this->admin), $this->admin);

        $this->assertSame(['5300 · Rent', '250000.000', '750000.000', '25.0%'], [$result->rows[0]['account'], $result->rows[0]['actual'], $result->rows[0]['remaining'], $result->rows[0]['used']]);
        $this->assertSame('350000.000', $result->rows[1]['actual'], 'The Expenses group includes rent and utilities');
        $this->assertSame('4000000.000', $result->totals['budget']);
        $this->assertSame($budget->name, $result->rows[0]['voucher']);
    }

    private function budget(array $rows, string $action = 'Stop'): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('budget'), $this->budgetData($rows, $action), $this->admin), $this->admin);
    }

    private function budgetData(array $rows, string $action = 'Stop'): array
    {
        return [
            'company_id' => $this->company->id,
            'fiscal_year_id' => FiscalYear::query()->where(['company_id' => $this->company->id, 'year_name' => $this->yearName()])->value('id'),
            'cost_center_id' => $this->company->default_cost_center_id,
            'action_if_exceeded' => $action,
            'accounts' => array_map(fn ($r) => ['account_id' => $this->account($r[0])->id, 'budget_amount' => $r[1]], $rows),
        ];
    }

    private function spend(string $account, string $amount): void
    {
        $this->documents->submit($this->journal([[$account, $amount, '0'], ['1110', '0', $amount]]), $this->admin);
    }

    private function yearName(): string
    {
        return (string) now()->year;
    }
}
