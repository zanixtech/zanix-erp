<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Models\GlEntry;
use App\Reports\Selling\AccountsReceivableReport;
use App\Selling\Controllers\PurchaseInvoiceController;
use App\Selling\Controllers\SalesInvoiceController;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class ReturnsTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $customer;

    private int $supplier;

    private int $fan;

    private int $main;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        $this->supplier = $this->documents->create(DocType::named('supplier'), ['name' => 'S-ALI', 'supplier_name' => 'Ali Trading',
            'supplier_group_id' => DB::table('supplier_groups')->where('supplier_group_name', 'Local')->value('id')], $this->admin)->id;
        $this->fan = $this->documents->create(DocType::named('item'), ['name' => 'FAN', 'item_name' => 'Ceiling fan',
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
        $this->main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');

        $this->buy('10', '40000');
    }

    public function test_a_returned_sale_comes_back_into_stock_at_its_cost_and_lowers_the_invoice(): void
    {
        $invoice = $this->sell('4', '60000');
        $return = app(SalesInvoiceController::class)->makeReturn($invoice, $this->admin);
        $row = $this->documents->rows($return, 'items')->first();
        $return = $this->documents->update($return, ['items' => [['id' => $row->id, 'item_id' => $this->fan, 'qty' => '1']]], $this->admin);
        $this->documents->submit($return, $this->admin);

        $this->assertSame('60000.000', $return->refresh()->grand_total);
        $this->assertSame(['180000.000', 'Partly Paid'], [(string) $invoice->refresh()->outstanding_amount, $invoice->status], 'The credit lowers what is owed on the invoice');
        $this->assertSame('7.000000', (string) DB::table('bins')->where('item_id', $this->fan)->value('actual_qty'));
        $gl = $this->gl($return);
        $this->assertSame(['60000.000', '60000.000', '40000.000', '40000.000'], [$gl['4100']['debit'], $gl['1130']['credit'], $gl['1140']['debit'], $gl['5100']['credit']], 'Sale reversed; the fan back at its cost');
        $this->assertSame('1.000000', (string) DB::table('sales_invoice_items')->where('parent_id', $invoice->id)->value('returned_qty'));
    }

    public function test_a_refund_pays_back_only_what_was_paid_and_the_rest_comes_off_what_is_owed(): void
    {
        $cash = DB::table('payment_methods')->where('method_name', 'Cash')->value('id');
        $invoice = $this->sell('2', '60000'); // 120,000 on account
        $this->documents->submit($this->documents->create(DocType::named('payment_entry'), ['customer_id' => $this->customer,
            'lines' => [['payment_method_id' => $cash, 'amount' => '50000']], 'references' => [['reference_name' => $invoice->name]]], $this->admin), $this->admin);

        $draft = app(SalesInvoiceController::class)->makeReturn($invoice->refresh(), $this->admin);
        $draft = $this->documents->update($draft, ['refund_mode' => 'Refund', 'payment_method_id' => $cash], $this->admin);
        $return = $this->documents->submit($draft, $this->admin);

        $this->assertSame(['0.000', 'Paid'], [(string) $invoice->refresh()->outstanding_amount, $invoice->status], 'What was still owed is cleared');
        $this->assertSame('70000.000', $return->refresh()->applied_to_invoice);
        $this->assertSame('50000.000', $this->gl($return)['1110']['credit'], 'Only the 50,000 paid goes back in cash');
        $report = app(AccountsReceivableReport::class)->run(['company_id' => $this->company->id], $this->admin);
        $this->assertSame(0, bccomp((string) $report->totals['outstanding'], '0', 3), 'The customer owes nothing and has no credit');

        $this->documents->cancel($return->refresh(), $this->admin);
        $this->assertSame('70000.000', (string) $invoice->refresh()->outstanding_amount, 'Cancelling owes it again');
    }

    public function test_a_return_gives_back_the_tax_its_invoice_charged_whatever_the_switch_says_now(): void
    {
        $tax = (int) Account::query()->where(['company_id' => $this->company->id, 'account_number' => '2140'])->value('id');
        $taxes = ['taxes' => [['account_id' => $tax, 'rate' => '10']]];
        $switch = fn (bool $on) => $this->company->forceFill(['taxes_enabled' => $on])->save();

        $switch(true);
        $sale = $this->sell('2', '60000', $taxes);
        $purchase = $this->buy('2', '40000', $taxes);
        $this->assertSame('132000.000', (string) $sale->refresh()->grand_total);

        $switch(false);
        $untaxed = $this->sell('1', '60000', $taxes);
        $this->assertSame('60000.000', (string) $untaxed->refresh()->grand_total);
        $return = $this->documents->submit(app(SalesInvoiceController::class)->makeReturn($sale, $this->admin), $this->admin);
        $this->assertSame(['12000.000', '132000.000'], [(string) $return->refresh()->total_taxes, (string) $return->grand_total]);
        $this->assertSame('12000.000', $this->gl($return)['2140']['debit']);
        $this->assertSame('0.000', (string) $sale->refresh()->outstanding_amount);
        $back = $this->documents->submit(app(PurchaseInvoiceController::class)->makeReturn($purchase, $this->admin), $this->admin);
        $this->assertSame('88000.000', (string) $back->refresh()->grand_total);

        // The other way round: switched on since, a sale made without tax gives none back, with a default template or not.
        $switch(true);
        $this->documents->create(DocType::named('tax_template'), ['template_name' => 'Sales tax', 'company_id' => $this->company->id, 'tax_type' => 'Sales', 'is_default' => true] + $taxes, $this->admin);
        $plain = app(SalesInvoiceController::class)->makeReturn($untaxed, $this->admin);
        $this->assertSame(['0.000', '60000.000'], [(string) $plain->refresh()->total_taxes, (string) $plain->grand_total]);
    }

    public function test_a_return_of_a_partly_billed_delivery_brings_back_only_what_was_billed(): void
    {
        $delivery = $this->documents->submit($this->documents->create(DocType::named('delivery_note'), ['customer_id' => $this->customer, 'set_warehouse_id' => $this->main,
            'items' => [['item_id' => $this->fan, 'qty' => '10', 'rate' => '60000']]], $this->admin), $this->admin);
        $line = DB::table('delivery_note_items')->where('parent_id', $delivery->id)->value('id');
        $invoice = $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $this->customer, 'update_stock' => false,
            'items' => [['item_id' => $this->fan, 'qty' => '4', 'rate' => '60000', 'dn_detail_id' => $line]]], $this->admin), $this->admin);
        $this->assertSame('0.000000', (string) DB::table('bins')->where('item_id', $this->fan)->value('actual_qty'));

        $return = $this->documents->submit(app(SalesInvoiceController::class)->makeReturn($invoice, $this->admin), $this->admin);

        $this->assertSame('4.000000', (string) DB::table('bins')->where('item_id', $this->fan)->value('actual_qty'), 'The 4 billed come back, not the 10 delivered');
        $this->assertSame('160000.000', $this->gl($return)['1140']['debit'], 'At their cost: 4 × 40,000');
    }

    public function test_a_purchase_return_gives_back_its_share_of_the_tax_withheld(): void
    {
        $category = $this->documents->create(DocType::named('tax_withholding_category'), ['category_name' => 'Suppliers 10%', 'company_id' => $this->company->id, 'rate' => '10',
            'account_id' => Account::query()->where(['company_id' => $this->company->id, 'account_number' => '2150'])->value('id')], $this->admin);
        DB::table('suppliers')->where('id', $this->supplier)->update(['tax_withholding_category_id' => $category->id]);
        $invoice = $this->buy('10', '10000'); // 100,000; 10,000 withheld; 90,000 owed
        $this->assertSame('90000.000', (string) $invoice->refresh()->outstanding_amount);

        $draft = app(PurchaseInvoiceController::class)->makeReturn($invoice, $this->admin);
        $row = $this->documents->rows($draft, 'items')->first();
        $return = $this->documents->submit($this->documents->update($draft, ['items' => [['id' => $row->id, 'item_id' => $this->fan, 'qty' => '5']]], $this->admin), $this->admin);

        $gl = $this->gl($return);
        $this->assertSame(['45000.000', '5000.000'], [$gl['2110']['debit'], $gl['2150']['debit']], 'Half the goods: 45,000 off the supplier, 5,000 less withheld');
        $this->assertSame('45000.000', (string) $invoice->refresh()->outstanding_amount);
        $this->assertSame('5000.000', (string) DB::table('purchase_returns')->where('id', $return->id)->value('withheld_share'));

        $this->documents->cancel($return->refresh(), $this->admin);
        $this->assertSame('90000.000', (string) $invoice->refresh()->outstanding_amount);
    }

    public function test_more_than_sold_is_refused_and_unused_credit_shows_on_the_account(): void
    {
        $invoice = $this->sell('2', '60000');
        $draft = app(SalesInvoiceController::class)->makeReturn($invoice, $this->admin);
        $row = $this->documents->rows($draft, 'items')->first();

        try {
            $this->documents->update($draft, ['items' => [['id' => $row->id, 'item_id' => $this->fan, 'qty' => '3']]], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame('Row 1: only 2 can still be returned (2 on the invoice).', $e->errors()['items.0.qty'][0]);
        }

        // Paid in full first, then returned: the credit stays on the account.
        $payment = $this->documents->create(DocType::named('payment_entry'), ['customer_id' => $this->customer, 'lines' => [['payment_method_id' => DB::table('payment_methods')->where('method_name', 'Cash')->value('id'), 'amount' => '120000']],
            'references' => [['reference_name' => $invoice->name]]], $this->admin);
        $this->documents->submit($payment, $this->admin);
        $return = $this->documents->submit($draft->refresh(), $this->admin);

        $this->assertSame('0.000', $return->refresh()->applied_to_invoice);
        $report = app(AccountsReceivableReport::class)->run(['company_id' => $this->company->id], $this->admin);
        $this->assertSame('-120000.000', $report->totals['outstanding'], 'The customer has 120,000 credit');

        $this->assertFalse(DB::table('sales_invoice_items')->where('parent_id', $invoice->id)->whereColumn('returned_qty', '<', 'qty')->exists(), 'Fully returned');
    }

    public function test_a_purchase_return_sends_goods_back_and_lowers_what_is_owed(): void
    {
        $invoice = DB::table('purchase_invoices')->orderBy('id')->first();
        $draft = app(PurchaseInvoiceController::class)->makeReturn(DocType::named('purchase_invoice')->newDocumentQuery()->find($invoice->id), $this->admin);
        $row = $this->documents->rows($draft, 'items')->first();
        $draft = $this->documents->update($draft, ['items' => [['id' => $row->id, 'item_id' => $this->fan, 'qty' => '3']]], $this->admin);
        $return = $this->documents->submit($draft, $this->admin);

        $this->assertSame('7.000000', (string) DB::table('bins')->where('item_id', $this->fan)->value('actual_qty'));
        $gl = $this->gl($return);
        $this->assertSame(['120000.000', '120000.000'], [$gl['2110']['debit'], $gl['1140']['credit']]);
        $this->assertSame('280000.000', (string) DB::table('purchase_invoices')->where('id', $invoice->id)->value('outstanding_amount'));

        $this->documents->cancel($return->refresh(), $this->admin);
        $this->assertSame(['10.000000', '400000.000'], [(string) DB::table('bins')->where('item_id', $this->fan)->value('actual_qty'), (string) DB::table('purchase_invoices')->where('id', $invoice->id)->value('outstanding_amount')]);
    }

    public function test_the_make_return_button(): void
    {
        $invoice = $this->sell('1', '60000');

        $this->withoutVite();
        $response = $this->post('http://acme.zanix.test/next/d/sales_invoice/'.$invoice->id.'/actions/makeReturn');

        $response->assertRedirect('/next/d/sales_return/'.DB::table('sales_returns')->sole()->id); // opens the draft return
    }

    private function sell(string $qty, string $rate, array $extra = []): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), $extra + ['customer_id' => $this->customer, 'set_warehouse_id' => $this->main,
            'items' => [['item_id' => $this->fan, 'qty' => $qty, 'rate' => $rate]]], $this->admin), $this->admin);
    }

    private function buy(string $qty, string $rate, array $extra = []): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('purchase_invoice'), $extra + ['supplier_id' => $this->supplier, 'set_warehouse_id' => $this->main,
            'items' => [['item_id' => $this->fan, 'qty' => $qty, 'rate' => $rate]]], $this->admin), $this->admin);
    }

    /** @return array<string, array{debit: string, credit: string}> */
    private function gl(Document $voucher): array
    {
        return GlEntry::query()->join('accounts', 'accounts.id', '=', 'gl_entries.account_id')
            ->where(['voucher_type' => $voucher->docType()->name, 'voucher_id' => $voucher->id, 'is_cancelled' => false])
            ->groupBy('accounts.account_number')->selectRaw('accounts.account_number, sum(debit) as debit, sum(credit) as credit')->get()
            ->mapWithKeys(fn ($r) => [$r->account_number => ['debit' => bcadd((string) $r->debit, '0', 3), 'credit' => bcadd((string) $r->credit, '0', 3)]])->all();
    }
}
