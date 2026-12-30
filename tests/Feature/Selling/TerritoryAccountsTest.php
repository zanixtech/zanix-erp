<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocStatus;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Models\GlEntry;
use App\Notices\NoticeDisplay;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use App\Selling\Controllers\SalesInvoiceController;
use App\Selling\SellingChain;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

/** Accounts per customer and per territory (spec §6.3), posted as NLD's ERPNext did. */
class TerritoryAccountsTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $erbil;

    private int $zone;

    private int $slemani;

    private int $erbilDebtors;

    private int $slemaniDebtors;

    private int $main;

    private int $fan;

    private int $supplier;

    private int $erbilCash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->documents = app(DocumentService::class);

        $this->erbilDebtors = $this->account('1131', 'Erbil Debtors', '1130', 'Asset');
        $this->slemaniDebtors = $this->account('1132', 'Slemani Debtors', '1130', 'Asset');
        $this->account('4101', 'Erbil Sales', '4100', 'Income');
        $this->account('5101', 'COGS Erbil', '5100', 'Expense');
        $this->account('5201', 'Discount Erbil', '5100', 'Expense');
        $this->erbilCash = $this->documents->create(DocType::named('payment_method'), ['method_name' => 'Erbil Cash', 'account_id' => $this->id('1115'),
            'company_id' => $this->company->id, 'is_enabled' => true], $this->admin)->id;
        $this->main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');

        $this->erbil = $this->territory('Erbil', true, [[
            'company_id' => $this->company->id, 'receivable_account_id' => $this->erbilDebtors, 'income_account_id' => $this->id('4101'),
            'cogs_account_id' => $this->id('5101'), 'discount_account_id' => $this->id('5201'), 'warehouse_id' => $this->main, 'payment_method_id' => $this->erbilCash, 'discount_percentage' => '10',
        ]]);
        $this->zone = $this->territory('Erbil Zone 1', false, [], $this->erbil);
        $this->slemani = $this->territory('Slemani', false, [['company_id' => $this->company->id, 'receivable_account_id' => $this->slemaniDebtors]]);

        $this->fan = $this->documents->create(DocType::named('item'), ['name' => 'FAN', 'item_name' => 'Ceiling fan',
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
        $this->documents->create(DocType::named('item_price'), ['item_id' => $this->fan, 'price_list_rate' => '60000',
            'price_list_id' => DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id')], $this->admin);
        $this->supplier = $this->documents->create(DocType::named('supplier'), ['name' => 'S-ALI', 'supplier_name' => 'Ali Trading',
            'supplier_group_id' => DB::table('supplier_groups')->where('supplier_group_name', 'Local')->value('id')], $this->admin)->id;
        $this->documents->submit($this->documents->create(DocType::named('purchase_invoice'), ['supplier_id' => $this->supplier, 'set_warehouse_id' => $this->main,
            'items' => [['item_id' => $this->fan, 'qty' => '10', 'rate' => '40000']]], $this->admin), $this->admin);
    }

    public function test_a_customer_gets_its_territorys_receivable_account(): void
    {
        $inZone = $this->customer('C-1', $this->zone);
        $this->assertSame([$this->erbilDebtors], $this->receivables($inZone), 'A zone without its own accounts uses Erbil\'s');

        $own = $this->customer('C-2', $this->zone, [['company_id' => $this->company->id, 'receivable_account_id' => $this->id('1130')]]);
        $this->assertSame([$this->id('1130')], $this->receivables($own), 'An account chosen on the customer is kept');

        $this->documents->update(DocType::named('customer')->newDocumentQuery()->find($own), ['territory_id' => $this->slemani], $this->admin);
        $this->assertSame([$this->slemaniDebtors], $this->receivables($own), 'Moving to another territory takes its account');

        $none = $this->customer('C-3');
        $this->assertSame([], $this->receivables($none), 'No territory, no row: the company\'s receivable account is used');

        try {
            $this->documents->update(DocType::named('customer')->newDocumentQuery()->find($none), ['accounts' => [['company_id' => $this->company->id, 'receivable_account_id' => $this->id('1100')]]], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('accounts.0.receivable_account_id', $e->errors(), 'A group account is refused');
        }
    }

    public function test_an_invoice_posts_to_the_territorys_accounts_with_the_discount_apart(): void
    {
        $invoice = $this->sell($this->customer('C-1', $this->zone), '2');

        $this->assertSame(['10.000000000', '12000.000', '108000.000', $this->erbilDebtors, $this->id('5201')], [(string) $invoice->additional_discount_percentage,
            (string) $invoice->discount_amount, (string) $invoice->grand_total, (int) $invoice->receivable_account_id, (int) $invoice->discount_account_id], 'The territory\'s usual 10%');
        $row = $this->documents->rows($invoice, 'items')->first();
        $this->assertSame([$this->id('4101'), $this->id('5101'), $this->main, '12000.000'], [(int) $row->income_account_id, (int) $row->expense_account_id, (int) $row->warehouse_id, (string) $row->distributed_discount_amount]);

        $this->assertSame([
            '1131' => ['108000.000', '0.000'], // the customer owes it, in Erbil Debtors
            '1140' => ['0.000', '80000.000'],
            '4101' => ['0.000', '120000.000'], // sold at the full amount
            '5101' => ['80000.000', '0.000'], // cost of the two fans, Erbil's
            '5201' => ['12000.000', '0.000'], // the discount, apart
        ], $this->gl($invoice));
    }

    public function test_invoice_rows_always_take_the_territorys_accounts_and_follow_the_customer(): void
    {
        $otherSales = $this->account('4190', 'Other Sales', '4100', 'Income');
        $duhok = $this->territory('Duhok', false, [['company_id' => $this->company->id, 'income_account_id' => $this->account('4103', 'Duhok Sales', '4100', 'Income'),
            'cogs_account_id' => $this->account('5103', 'COGS Duhok', '5100', 'Expense')]]);
        $draft = $this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $this->customer('C-1', $this->zone), 'company_id' => $this->company->id,
            'items' => [['item_id' => $this->fan, 'qty' => '1', 'income_account_id' => $otherSales]]], $this->admin);
        $row = $this->documents->rows($draft, 'items')->sole();
        $this->assertSame([$this->id('4101'), $this->id('5101')], [(int) $row->income_account_id, (int) $row->expense_account_id], 'As in NLD\'s ERPNext: the territory\'s, even over one chosen on the row');

        $draft = $this->documents->update($draft, ['customer_id' => $this->customer('C-2', $duhok), 'items' => [['id' => $row->id, 'item_id' => $this->fan, 'qty' => '1',
            'income_account_id' => $row->income_account_id, 'expense_account_id' => $row->expense_account_id]]], $this->admin);
        $row = $this->documents->rows($draft, 'items')->sole();
        $this->assertSame([$this->id('4103'), $this->id('5103')], [(int) $row->income_account_id, (int) $row->expense_account_id], 'Another customer: their territory\'s accounts');
    }

    public function test_the_accounts_table_shows_some_fields_and_each_row_opens_to_all_of_them(): void
    {
        $accounts = collect($this->withoutVite()->get('http://acme.zanix.test/next/d/territory/new')->inertiaProps('layout'))
            ->flatMap(fn (array $tab) => collect($tab['sections'])->flatMap(fn (array $section) => collect($section['columns'])->flatten(1)))->firstWhere('name', 'accounts');

        $this->assertSame(['company_id', 'receivable_account_id', 'income_account_id'], array_column($accounts['columns'], 'name'));
        $this->assertSame(['company_id', 'receivable_account_id', 'income_account_id', 'cogs_account_id', 'discount_account_id', 'warehouse_id', 'payment_method_id',
            'discount_percentage', 'discount_amount'], array_column($accounts['rowFields'], 'name'), 'Cost of goods, discount, warehouse and cash can be seen and changed');
    }

    public function test_choosing_the_customer_fills_in_their_territorys_defaults_at_once(): void
    {
        $customer = $this->customer('C-1', $this->zone);
        $fetch = fn (string $doctype, int $id) => collect($this->getJson("http://acme.zanix.test/next/d/{$doctype}/fetch/customer_id?value={$id}&context[company_id]={$this->company->id}")
            ->assertOk()->json())->keyBy('name');

        $invoice = $fetch('sales_invoice', $customer);
        $this->assertSame([(string) $this->zone, (string) $this->main, '10.000000000', null, (string) $this->erbilDebtors, (string) $this->id('5201')],
            [$invoice['territory_id']['value'], $invoice['set_warehouse_id']['value'], (string) $invoice['additional_discount_percentage']['value'], $invoice['discount_amount']['value'],
                $invoice['receivable_account_id']['value'], $invoice['discount_account_id']['value']], 'Erbil Zone 1 uses Erbil\'s: warehouse, usual 10%, accounts');
        $this->assertTrue($invoice['set_warehouse_id']['default'], 'A default: the form keeps a warehouse the user chose');
        $this->assertArrayNotHasKey('default', $invoice['territory_id'], 'The territory is always the customer\'s');
        $this->assertSame('Erbil Debtors · 1131', $invoice['receivable_account_id']['label'] ?? null);

        $order = $fetch('sales_order', $customer);
        $this->assertSame([(string) $this->main, '10.000000000'], [$order['set_warehouse_id']['value'], (string) $order['additional_discount_percentage']['value']]);
        $this->assertFalse($order->has('receivable_account_id'), 'An order posts nothing');

        $plain = $fetch('sales_invoice', $this->customer('C-9'));
        $this->assertSame([null, null], [$plain['set_warehouse_id']['value'], $plain['additional_discount_percentage']['value']],
            'No territory: nothing to fill, and what the customer before filled is cleared');
    }

    public function test_a_return_and_a_payment_come_off_the_same_accounts(): void
    {
        $customer = $this->customer('C-1', $this->zone);
        $invoice = $this->sell($customer, '2');

        $return = app(SalesInvoiceController::class)->makeReturn($invoice, $this->admin);
        $row = $this->documents->rows($return, 'items')->first();
        $return = $this->documents->submit($this->documents->update($return, ['items' => [['id' => $row->id, 'item_id' => $this->fan, 'qty' => '1']]], $this->admin), $this->admin);
        $this->assertSame([
            '1131' => ['0.000', '54000.000'],
            '1140' => ['40000.000', '0.000'],
            '4101' => ['60000.000', '0.000'], // the sale comes back at its full amount
            '5101' => ['0.000', '40000.000'],
            '5201' => ['0.000', '6000.000'], // and its share of the discount back out
        ], $this->gl($return));

        $payment = $this->documents->submit($this->documents->create(DocType::named('payment_entry'), ['payment_type' => 'Receive', 'customer_id' => $customer,
            'company_id' => $this->company->id, 'lines' => [['payment_method_id' => DB::table('payment_methods')->where('method_name', 'Cash')->value('id'), 'amount' => '54000']],
            'references' => [['reference_name' => $invoice->name, 'allocated_amount' => '54000']]], $this->admin), $this->admin);
        $this->assertSame(['0.000', '54000.000'], $this->gl($payment)['1131']);
        $this->assertSame('0.000', (string) $invoice->refresh()->outstanding_amount);
        $this->assertSame('0.000', bcadd((string) GlEntry::query()->where(['account_id' => $this->erbilDebtors, 'is_cancelled' => false])->sum(DB::raw('debit - credit')), '0', 3), 'Erbil Debtors is settled');
    }

    public function test_an_order_passes_its_discount_to_the_invoice_in_proportion(): void
    {
        $order = $this->documents->submit($this->documents->create(DocType::named('sales_order'), ['customer_id' => $this->customer('C-1', $this->zone),
            'company_id' => $this->company->id, 'discount_amount' => '10000', 'items' => [['item_id' => $this->fan, 'qty' => '2']]], $this->admin), $this->admin);
        $this->assertSame([null, '10000.000'], [$order->additional_discount_percentage, (string) $order->discount_amount], 'A typed amount, not the territory\'s %');

        $invoice = app(SellingChain::class)->make($order, 'sales_invoice', $this->admin, fn ($r) => '1');
        $this->assertSame('5000.000', (string) $invoice->discount_amount, 'Half the order billed: half its discount');
    }

    public function test_a_payment_is_refused_for_an_invoice_kept_in_another_account(): void
    {
        $customer = $this->customer('C-1', $this->zone);
        $invoice = $this->sell($customer, '1');
        $this->documents->update(DocType::named('customer')->newDocumentQuery()->find($customer), ['territory_id' => $this->slemani], $this->admin);

        try {
            $this->documents->create(DocType::named('payment_entry'), ['payment_type' => 'Receive', 'customer_id' => $customer, 'company_id' => $this->company->id,
                'lines' => [['payment_method_id' => DB::table('payment_methods')->where('method_name', 'Cash')->value('id'), 'amount' => '54000']],
                'references' => [['reference_name' => $invoice->name, 'allocated_amount' => '54000']]], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('is owed in account Erbil Debtors', $e->errors()['references.0.reference_name'][0]);
        }
    }

    public function test_money_taken_without_saying_how_goes_to_the_territorys_cash(): void
    {
        $customer = $this->customer('C-1', $this->zone);
        $invoice = $this->sell($customer, '1', ['paid_now_amount' => '50000']);
        $this->assertSame([$this->erbilCash, '4000.000'], [(int) $invoice->paid_now_method_id, (string) $invoice->outstanding_amount], 'An amount paid now, "Paid With" empty');
        $this->assertSame((int) DB::table('payment_methods')->where('id', $this->erbilCash)->value('account_id'), (int) $invoice->paid_now_account_id, 'Its cash account is shown');
        $paidNow = DocType::named('payment_entry')->newDocumentQuery()->where(['paid_with_type' => 'sales_invoice', 'paid_with_id' => $invoice->id])->sole();
        $this->assertSame(['50000.000', '0.000'], $this->gl($paidNow)['1115']);

        $return = app(SalesInvoiceController::class)->makeReturn($invoice, $this->admin);
        $return = $this->documents->update($return, ['refund_mode' => 'Refund'], $this->admin);
        $this->assertSame($this->erbilCash, (int) $return->payment_method_id, 'A refund that doesn\'t say how');

        $payment = $this->documents->create(DocType::named('payment_entry'), ['payment_type' => 'Receive', 'customer_id' => $customer, 'company_id' => $this->company->id,
            'lines' => [['amount' => '4000']], 'references' => [['reference_name' => $invoice->name, 'allocated_amount' => '4000']]], $this->admin);
        $this->assertSame($this->erbilCash, (int) $this->documents->rows($payment, 'lines')->first()->payment_method_id, 'A payment line without a method');

        try {
            $this->documents->create(DocType::named('payment_entry'), ['payment_type' => 'Receive', 'customer_id' => $this->customer('C-2', $this->slemani),
                'company_id' => $this->company->id, 'lines' => [['amount' => '4000']]], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines.0.payment_method_id', $e->errors(), 'Slemani has no cash payment method: the payment must say how');
        }
    }

    public function test_an_invoice_with_a_submitted_return_cannot_be_cancelled_under_it(): void
    {
        $invoice = $this->sell($this->customer('C-1', $this->zone), '2', ['update_stock' => true]);
        $return = $this->documents->submit(app(SalesInvoiceController::class)->makeReturn($invoice, $this->admin), $this->admin);

        try {
            $this->documents->cancel($invoice->refresh(), $this->admin);
            $this->fail('Cancelled under its return');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($return->name, $e->errors()['docstatus'][0]);
        }

        $this->documents->cancel($return->refresh(), $this->admin);
        $this->assertSame(DocStatus::Cancelled, $this->documents->cancel($invoice->refresh(), $this->admin)->docstatus, 'Once the return is cancelled');
    }

    public function test_the_territorys_van_takes_the_goods_out_on_the_first_save(): void
    {
        DB::table('warehouses')->where('id', $this->main)->update(['is_van' => true]);

        $invoice = $this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $this->customer('C-1', $this->zone), 'company_id' => $this->company->id,
            'update_stock' => false, 'items' => [['item_id' => $this->fan, 'qty' => '1']]], $this->admin);

        $this->assertSame([$this->main, true], [(int) $invoice->set_warehouse_id, (bool) $invoice->update_stock], 'The warehouse from the territory is a van');
    }

    public function test_the_territorys_usual_discount_amount_is_in_the_companys_currency(): void
    {
        DB::table('territory_accounts')->where(['parent_type' => 'territory', 'parent_id' => $this->erbil])->update(['discount_percentage' => null, 'discount_amount' => '15000']);
        $usd = $this->currencyId('USD');

        $invoice = $this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $this->customer('C-1', $this->zone), 'company_id' => $this->company->id,
            'currency_id' => $usd, 'conversion_rate' => '1500', 'items' => [['item_id' => $this->fan, 'qty' => '1', 'rate' => '40']]], $this->admin);

        $this->assertSame('10.000', (string) $invoice->discount_amount, '15,000 in the company\'s currency is 10 dollars');
    }

    public function test_a_discount_booked_apart_leaves_out_a_tax_included_in_the_price(): void
    {
        $this->company->update(['taxes_enabled' => true]);
        $invoice = $this->sell($this->customer('C-1', $this->zone), '1', ['taxes' => [['account_id' => $this->id('2140'), 'rate' => '10', 'included_in_price' => true]]]);
        $this->assertSame(['6000.000', '54000.000'], [(string) $invoice->discount_amount, (string) $invoice->grand_total], '10% off 60,000 with tax');

        $gl = $this->gl($invoice);
        $this->assertSame('54000.000', $gl['1131'][0], 'The customer owes what they pay');
        $this->assertSame('4909.091', $gl['2140'][1], 'The tax in 54,000');
        $this->assertSame(['5454.545', '54545.454'], [$gl['5201'][0], $gl['4101'][1]], 'The sale and its discount without the tax: 60,000 and 6,000 less 10/110');
    }

    public function test_selling_below_cost_counts_the_discount_on_the_whole_invoice(): void
    {
        $this->actingAs($this->admin);
        $this->flushSession();
        // 42,000 against a cost of 40,000, less the territory's 10%: 37,800.
        $this->post('http://acme.zanix.test/next/d/sales_invoice', ['values' => ['customer_id' => $this->customer('C-1', $this->zone), 'company_id' => $this->company->id,
            'set_warehouse_id' => $this->main, 'items' => [['item_id' => $this->fan, 'qty' => '1', 'rate' => '42000']]]])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertContains('Selling below cost', array_column(session(NoticeDisplay::SESSION_KEY, []), 'title'));
    }

    public function test_the_form_works_out_line_amounts_and_totals_as_they_are_typed_without_saving(): void
    {
        $this->actingAs($this->admin);
        $before = DB::table('sales_invoices')->count();
        $answer = $this->postJson('http://acme.zanix.test/next/d/sales_invoice/calculate', ['values' => ['customer_id' => $this->customer('C-3', $this->slemani), 'company_id' => $this->company->id,
            'items' => [['item_id' => $this->fan, 'qty' => '2', 'rate' => '42000']]]])->assertOk()->json('values');

        $this->assertSame('84000.000', (string) $answer['items'][0]['amount'], 'Quantity × rate');
        $this->assertSame('42000', $answer['items'][0]['rate'], 'The rate typed is kept as it is');
        $this->assertArrayNotHasKey('qty', $answer['items'][0], 'What only the user types is not sent back');
        $this->assertArrayHasKey('grand_total', $answer);
        $this->assertArrayNotHasKey('customer_id', $answer);
        $this->assertSame($before, DB::table('sales_invoices')->count(), 'Nothing saved');

        $this->postJson('http://acme.zanix.test/next/d/sales_invoice/calculate', ['values' => []])->assertOk()->assertJson(['values' => []]);
    }

    public function test_a_submitted_invoice_shows_its_total_with_the_currency_and_in_words(): void
    {
        $this->actingAs($this->admin);
        $this->withoutVite();
        $invoice = $this->sell($this->customer('C-5', $this->zone), '1');

        $totals = $this->get("http://acme.zanix.test/next/d/sales_invoice/{$invoice->getKey()}")->assertOk()->inertiaProps('extras.totals');
        $this->assertSame('grand_total', $totals['field']);
        $this->assertSame(DB::table('currencies')->where('id', $invoice->currency_id)->value('code'), $totals['currency']);
        $this->assertNotEmpty($totals['inWords']);
    }

    public function test_an_amount_paid_now_shows_the_territorys_cash_before_saving(): void
    {
        $this->actingAs($this->admin);
        $values = ['customer_id' => $this->customer('C-4', $this->zone), 'company_id' => $this->company->id, 'items' => [['item_id' => $this->fan, 'qty' => '1', 'rate' => '42000']]];
        $url = 'http://acme.zanix.test/next/d/sales_invoice/calculate';

        $this->assertNull($this->postJson($url, ['values' => $values])->json('fills.paid_now_method_id'), 'On credit until money is entered');

        $answer = $this->postJson($url, ['values' => $values + ['paid_now_amount' => '10000']])->json();
        $this->assertSame($this->erbilCash, (int) $answer['fills']['paid_now_method_id']);
        $this->assertSame((int) DB::table('payment_methods')->where('id', $this->erbilCash)->value('account_id'), (int) $answer['values']['paid_now_account_id']);
    }

    public function test_a_submitted_invoice_takes_a_payment_and_stays_open(): void
    {
        $this->actingAs($this->admin);
        $this->withoutVite();
        $invoice = $this->sell($this->customer('C-6', $this->zone), '1');
        $page = "http://acme.zanix.test/next/d/sales_invoice/{$invoice->getKey()}";
        $url = $page.'/actions/addPayment';

        $action = collect($this->get($page)->assertOk()->inertiaProps('actions'))->firstWhere('name', 'addPayment');
        $fields = collect($action['fields'])->keyBy('name');
        $this->assertSame('54000.000', $fields['amount']['value'], 'Starts at what is still owed');
        $this->assertSame($this->erbilCash, (int) $fields['payment_method_id']['value'], 'The territory\'s cash');

        $this->from($page)->post($url, ['data' => ['amount' => '60000', 'posting_date' => now()->toDateString(), 'payment_method_id' => $this->erbilCash]])
            ->assertSessionHasErrors(['data.amount']);
        $this->from($page)->post($url, ['data' => ['amount' => '20000', 'posting_date' => now()->toDateString(), 'payment_method_id' => $this->erbilCash, 'reference_no' => 'R-7']])
            ->assertRedirect($page);

        $payment = DocType::named('payment_entry')->newDocumentQuery()->where('reference_no', 'R-7')->sole();
        $this->assertSame(DocStatus::Submitted, $payment->docstatus, 'Submitted at once');
        $this->assertSame(['20000.000', '0.000'], $this->gl($payment)['1115']);
        $this->assertSame('34000.000', (string) $invoice->refresh()->outstanding_amount);

        $this->from($page)->post($url, ['data' => ['amount' => '34000', 'posting_date' => now()->toDateString(), 'payment_method_id' => $this->erbilCash]])->assertRedirect($page);
        $this->assertSame('0.000', (string) $invoice->refresh()->outstanding_amount);
        $this->post($url, ['data' => []])->assertNotFound(); // paid: no longer shown

        $draft = $this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $this->customer('C-7', $this->zone), 'company_id' => $this->company->id,
            'items' => [['item_id' => $this->fan, 'qty' => '1']]], $this->admin);
        $this->post("http://acme.zanix.test/next/d/sales_invoice/{$draft->getKey()}/actions/addPayment", ['data' => []])->assertNotFound();
    }

    public function test_a_discount_after_the_sale_comes_off_the_receivable_and_what_is_owed(): void
    {
        $this->actingAs($this->admin);
        $this->withoutVite();
        $invoice = $this->sell($this->customer('C-8', $this->zone), '1'); // 60,000 less the territory's 10%: 54,000 owed
        $page = "http://acme.zanix.test/next/d/sales_invoice/{$invoice->getKey()}";
        $url = $page.'/actions/giveDiscount';

        $action = collect($this->get($page)->assertOk()->inertiaProps('actions'))->firstWhere('name', 'giveDiscount');
        $fields = collect($action['fields'])->keyBy('name');
        $this->assertSame($this->id('5201'), (int) $fields['discount_account_id']['value'], 'The territory\'s discount account');

        $ask = fn (array $data) => $this->from($page)->post($url, ['data' => $data + ['posting_date' => now()->toDateString(), 'discount_account_id' => $this->id('5201')]]);
        $ask(['amount' => '54001'])->assertSessionHasErrors(['data.amount']);
        $ask(['amount' => '100', 'posting_date' => $invoice->posting_date->copy()->subDay()->toDateString()])->assertSessionHasErrors(['data.posting_date']);
        $ask(['amount' => '4000', 'remarks' => 'Paid early'])->assertRedirect($page);

        $discount = DocType::named('invoice_discount')->newDocumentQuery()->where('sales_invoice_id', $invoice->id)->sole();
        $this->assertSame(DocStatus::Submitted, $discount->docstatus);
        $this->assertSame(['1131' => ['0.000', '4000.000'], '5201' => ['4000.000', '0.000']], $this->gl($discount), 'Off the receivable the invoice was booked to');
        $this->assertSame($invoice->customer_id, (int) GlEntry::query()->where(['voucher_type' => 'invoice_discount', 'voucher_id' => $discount->id, 'account_id' => $this->erbilDebtors])->value('party_id'));
        $invoice->refresh();
        $this->assertSame(['50000.000', 'Partly Paid'], [(string) $invoice->outstanding_amount, $invoice->status]);
        $this->assertContains($discount->name, collect($this->get($page)->inertiaProps('extras.summary.details'))->pluck('value')->all(), 'Listed on the invoice');

        // The invoice can't be cancelled under its discount; cancelling the discount owes it again.
        try {
            $this->documents->cancel($invoice, $this->admin);
            $this->fail('Cancelled under its discount');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($discount->name, $e->errors()['docstatus'][0]);
        }
        $this->documents->cancel($discount, $this->admin);
        $this->assertSame([], $this->gl($discount));
        $this->assertSame(['54000.000', 'Unpaid'], [(string) $invoice->refresh()->outstanding_amount, $invoice->status]);

        // A taxed invoice: its tax was worked out on the full amount, so no discount after the sale.
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['total_taxes' => '100']);
        $this->post($url, ['data' => []])->assertNotFound();
    }

    public function test_a_discount_after_the_sale_counts_in_the_users_discount_limit(): void
    {
        $invoice = $this->sell($this->customer('C-9', $this->zone), '1'); // already 10% off
        $roles = app(RoleManager::class);
        $role = $roles->create('Collector');
        $roles->setPermissions($role, [DocType::named('sales_invoice')->id => ['read'], DocType::named('invoice_discount')->id => ['read', 'create', 'submit']]);
        $roles->setControls($role, '12', false);
        $collector = app(UserManager::class)->create(['name' => 'Collector', 'email' => 'collector@acme.test', 'password' => 'secret-secret-1']);
        $collector->roles()->attach($role);
        $this->actingAs($collector);
        $url = "http://acme.zanix.test/next/d/sales_invoice/{$invoice->getKey()}/actions/giveDiscount";
        $data = ['posting_date' => now()->toDateString(), 'discount_account_id' => $this->id('5201')];

        $this->post($url, ['data' => $data + ['amount' => '1000']])->assertSessionHasNoErrors(); // 11.67% in all
        $this->assertSame('53000.000', (string) $invoice->refresh()->outstanding_amount);
        $this->post($url, ['data' => $data + ['amount' => '1000']])->assertSessionHasErrors(['data.amount' => 'With this, '.$invoice->name.' would have 13.33% off in all, more than your 12% limit. Ask someone allowed a bigger discount.']);
        $this->assertSame('53000.000', (string) $invoice->refresh()->outstanding_amount);
        $this->assertSame(0, DB::table('invoice_discounts')->where('docstatus', 0)->count(), 'No draft left behind');
    }

    public function test_selling_from_stock_without_a_cost_of_goods_account_says_so(): void
    {
        $this->company->update(['default_cogs_account_id' => null]);
        $invoice = $this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $this->customer('C-2', $this->slemani), 'company_id' => $this->company->id,
            'update_stock' => true, 'set_warehouse_id' => $this->main, 'items' => [['item_id' => $this->fan, 'qty' => '1']]], $this->admin);

        try {
            $this->documents->submit($invoice, $this->admin);
            $this->fail('Submitted without a cost of goods account');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('cost of goods sold account', $e->errors()['company_id'][0]);
        }
    }

    private function sell(int $customer, string $qty, array $extra = []): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), $extra + ['customer_id' => $customer, 'company_id' => $this->company->id,
            'items' => [['item_id' => $this->fan, 'qty' => $qty]]], $this->admin), $this->admin)->refresh();
    }

    private function customer(string $code, ?int $territory = null, array $accounts = []): int
    {
        return $this->documents->create(DocType::named('customer'), ['name' => $code, 'phone' => self::uniquePhone(), 'customer_name' => "{$code} shop", 'territory_id' => $territory, 'accounts' => $accounts,
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
    }

    /** @return list<int> */
    private function receivables(int $customer): array
    {
        return DB::table('customer_accounts')->where(['parent_type' => 'customer', 'parent_id' => $customer])->pluck('receivable_account_id')->map(fn ($v) => (int) $v)->all();
    }

    private function territory(string $name, bool $group, array $accounts, ?int $parent = null): int
    {
        return $this->documents->create(DocType::named('territory'), ['territory_name' => $name, 'is_group' => $group, 'parent_territory_id' => $parent, 'accounts' => $accounts], $this->admin)->id;
    }

    private function account(string $number, string $name, string $sibling, string $root): int
    {
        return $this->documents->create(DocType::named('account'), ['account_name' => $name, 'account_number' => $number, 'company_id' => $this->company->id,
            'parent_account_id' => Account::query()->find($this->id($sibling))->parent_account_id, 'root_type' => $root], $this->admin)->id;
    }

    private function id(string $number): int
    {
        return (int) Account::query()->where(['company_id' => $this->company->id, 'account_number' => $number])->value('id');
    }

    /** @return array<string, array{0: string, 1: string}> account number => [debit, credit] */
    private function gl(Document $voucher): array
    {
        return GlEntry::query()->join('accounts', 'accounts.id', '=', 'gl_entries.account_id')
            ->where(['voucher_type' => $voucher->docType()->name, 'voucher_id' => $voucher->id, 'is_cancelled' => false])
            ->groupBy('accounts.account_number')->orderBy('accounts.account_number')->selectRaw('accounts.account_number, sum(debit) as debit, sum(credit) as credit')->get()
            ->mapWithKeys(fn ($r) => [$r->account_number => [bcadd((string) $r->debit, '0', 3), bcadd((string) $r->credit, '0', 3)]])->all();
    }
}
