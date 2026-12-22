<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use App\Reports\Accounting\GeneralLedgerReport;
use App\Reports\ReportRegistry;
use App\Reports\Selling\CustomerLedgerSummaryReport;
use App\Reports\Selling\CustomerStatementReport;
use App\Reports\Selling\FreeItemsReport;
use App\Reports\Selling\SalesAndDiscountsReport;
use App\Selling\Controllers\SalesInvoiceController;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class CustomerReportsTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $customer;

    private int $other;

    private int $fan;

    private int $main;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $group = DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id');
        $this->customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home', 'customer_group_id' => $group], $this->admin)->id;
        $this->other = $this->documents->create(DocType::named('customer'), ['name' => 'C-RAWA', 'phone' => self::uniquePhone(), 'customer_name' => 'Rawa Market', 'customer_group_id' => $group], $this->admin)->id;
        $supplier = $this->documents->create(DocType::named('supplier'), ['name' => 'S-ALI', 'supplier_name' => 'Ali Trading',
            'supplier_group_id' => DB::table('supplier_groups')->where('supplier_group_name', 'Local')->value('id')], $this->admin)->id;
        $this->fan = $this->documents->create(DocType::named('item'), ['name' => 'FAN', 'item_name' => 'Ceiling fan',
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
        $this->main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');
        $this->documents->submit($this->documents->create(DocType::named('purchase_invoice'), ['supplier_id' => $supplier, 'set_warehouse_id' => $this->main,
            'items' => [['item_id' => $this->fan, 'qty' => '20', 'rate' => '40000']]], $this->admin), $this->admin);
        $this->documents->create(DocType::named('item_price'), ['item_id' => $this->fan, 'price_list_rate' => '65000',
            'price_list_id' => DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id')], $this->admin);
    }

    public function test_the_ledger_summary_adds_up_each_customers_period_from_the_books(): void
    {
        $this->history();
        $this->sell($this->other, [['qty' => '1', 'rate' => '60000']]);

        $report = app(CustomerLedgerSummaryReport::class);
        $today = now()->toDateString();
        $row = $report->run(['company_id' => $this->company->id, 'from_date' => $today, 'to_date' => $today, 'customer_id' => $this->customer], $this->admin)->rows;
        $this->assertCount(1, $row, 'Only the chosen customer');
        $this->assertSame(['opening' => '0.000', 'invoiced' => '240000.000', 'returned' => '60000.000', 'paid' => '100000.000', 'discounts' => '5000.000', 'other' => '0.000', 'closing' => '75000.000'],
            array_intersect_key($row[0], array_flip(['opening', 'invoiced', 'returned', 'paid', 'discounts', 'other', 'closing'])));

        $tomorrow = now()->addDay()->toDateString();
        $next = $report->run(['company_id' => $this->company->id, 'from_date' => $tomorrow, 'to_date' => $tomorrow], $this->admin);
        $this->assertSame(['75000.000', '60000.000'], collect($next->rows)->pluck('opening')->all(), 'What they owed carries over as the opening balance');
        $gl = DB::table('gl_entries')->where(['party_type' => 'customer', 'is_cancelled' => false])->selectRaw('sum(debit) - sum(credit) as b')->value('b');
        $this->assertSame(0, bccomp((string) $gl, $next->totals['closing'], 3), 'It agrees with the books');
    }

    public function test_sales_and_discounts_shows_each_invoice_from_sale_to_what_is_owed(): void
    {
        $invoice = $this->history();

        $rows = app(SalesAndDiscountsReport::class)->run(['company_id' => $this->company->id, 'from_date' => now()->toDateString(), 'to_date' => now()->toDateString()], $this->admin)->rows;
        $this->assertSame($invoice->name, $rows[0]['invoice']);
        $this->assertSame(['line_discounts' => '20000.000', 'grand_total' => '240000.000', 'returned' => '60000.000', 'discount_after' => '5000.000', 'net' => '175000.000',
            'collected' => '100000.000', 'outstanding' => '75000.000'],
            array_intersect_key($rows[0], array_flip(['line_discounts', 'grand_total', 'returned', 'discount_after', 'net', 'collected', 'outstanding'])));
    }

    public function test_free_items_show_what_was_given_away_and_what_it_cost(): void
    {
        $this->documents->create(DocType::named('pricing_rule'), ['title' => 'Buy 2 get 1', 'company_id' => $this->company->id, 'applies_to' => 'Selling',
            'apply_on' => 'Item', 'item_id' => $this->fan, 'rule_type' => 'Free Item', 'min_qty' => '2', 'free_qty' => '1'], $this->admin);
        $this->sell($this->customer, [['qty' => '2', 'rate' => '60000']]);
        $this->sell($this->other, [['qty' => '2', 'rate' => '60000']]);

        $filters = ['company_id' => $this->company->id, 'from_date' => now()->toDateString(), 'to_date' => now()->toDateString()];
        $report = app(FreeItemsReport::class)->run($filters, $this->admin);
        $this->assertSame([['Jaff Home', '1', '65000.000', '0.000', '40000.000'], ['Rawa Market', '1', '65000.000', '0.000', '40000.000']],
            collect($report->rows)->map(fn ($r) => [$r['customer'], $r['qty'], $r['list'], $r['charged'], $r['cost']])->all(), 'Only the free rows, at the price list and their stock cost');

        $byItem = app(FreeItemsReport::class)->run($filters + ['by_item' => true], $this->admin)->rows;
        $this->assertSame(['2', '2', '80000.000'], [$byItem[0]['qty'], $byItem[0]['customers'], $byItem[0]['cost']]);
    }

    /** 4 fans at 60,000 (65,000 on the list), 100,000 paid, 1 returned, 5,000 discount after the sale: 75,000 still owed. */
    public function test_the_statement_lists_one_customers_account_line_by_line(): void
    {
        $this->history();
        $this->sell($this->other, [['qty' => '1', 'rate' => '60000']]);
        $today = now()->toDateString();

        $statement = app(CustomerStatementReport::class)->run(['company_id' => $this->company->id, 'from_date' => $today, 'to_date' => $today, 'customer_id' => $this->customer], $this->admin);

        $this->assertSame(['posting_date', 'voucher', 'voucher_type', 'debit', 'credit', 'balance', 'remarks'], array_column($statement->columns, 'key'), 'No accounts, cost centers or other parties');
        $lines = array_map(fn ($r) => [$r['debit'] ?? null, $r['credit'] ?? null, $r['balance']], $statement->rows);
        $this->assertSame([
            [null, null, '0.000'],                     // opening balance
            ['240000.000', null, '240000.000'],        // the invoice
            [null, '100000.000', '140000.000'],        // paid
            [null, '60000.000', '80000.000'],          // one fan returned
            [null, '5000.000', '75000.000'],           // discount after the sale
            ['75000.000', null, '75000.000'],          // closing balance: still owed
        ], $lines);
        $rows = $statement->rows;
        $this->assertSame(['Opening balance', 'Closing balance'], [$rows[0]['voucher'], $rows[count($rows) - 1]['voucher']]);
        $this->assertSame(['240000.000', '165000.000'], [$statement->totals['debit'], $statement->totals['credit']]);
        $this->assertArrayNotHasKey('account', $statement->rows[1]);
    }

    public function test_a_sales_rep_who_may_see_customers_opens_the_statement_but_not_the_ledger(): void
    {
        $roles = app(RoleManager::class);
        $role = $roles->create('Sale Rep');
        $roles->setPermissions($role, [DB::table('doc_types')->where('name', 'customer')->value('id') => ['read']]);
        $rep = app(UserManager::class)->create(['name' => 'Rep', 'email' => 'rep@acme.test', 'password' => 'secret-secret-1', 'default_company_id' => $this->company->id]);
        $rep->roles()->attach($role);

        $this->assertTrue(ReportRegistry::canOpen($rep, app(CustomerStatementReport::class)));
        $this->assertFalse(ReportRegistry::canOpen($rep, app(GeneralLedgerReport::class)), 'The books stay closed');

        $this->sell($this->customer, [['qty' => '1', 'rate' => '60000']]);
        $today = now()->toDateString();
        $rows = app(CustomerStatementReport::class)->run(['company_id' => $this->company->id, 'from_date' => $today, 'to_date' => $today, 'customer_id' => $this->customer], $rep)->rows;
        $this->assertSame('60000.000', $rows[1]['debit']);

        try {
            app(CustomerStatementReport::class)->run(['company_id' => $this->company->id, 'from_date' => $today, 'to_date' => $today], $rep);
            $this->fail('A statement needs its customer');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('customer_id', $e->errors());
        }
    }

    private function history(): Document
    {
        $invoice = $this->sell($this->customer, [['qty' => '4', 'rate' => '60000']]);
        $this->documents->submit($this->documents->create(DocType::named('payment_entry'), ['customer_id' => $this->customer,
            'lines' => [['payment_method_id' => DB::table('payment_methods')->where('method_name', 'Cash')->value('id'), 'amount' => '100000']],
            'references' => [['reference_name' => $invoice->name]]], $this->admin), $this->admin);
        $return = app(SalesInvoiceController::class)->makeReturn($invoice->refresh(), $this->admin);
        $row = $this->documents->rows($return, 'items')->first();
        $this->documents->submit($this->documents->update($return, ['items' => [['id' => $row->id, 'item_id' => $this->fan, 'qty' => '1']]], $this->admin), $this->admin);
        app(SalesInvoiceController::class)->giveDiscount($invoice->refresh(), $this->admin, ['amount' => '5000', 'posting_date' => now()->toDateString(),
            'discount_account_id' => DB::table('accounts')->where(['root_type' => 'Expense', 'is_group' => false, 'company_id' => $this->company->id])->orderBy('account_number')->value('id')]);

        return $invoice->refresh();
    }

    private function sell(int $customer, array $rows): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $customer, 'set_warehouse_id' => $this->main,
            'items' => array_map(fn ($r) => $r + ['item_id' => $this->fan], $rows)], $this->admin), $this->admin);
    }
}
