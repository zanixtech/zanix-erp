<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Selling\Approvals;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class PaidNowTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $customer;

    private int $service;

    private int $cash;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id'),
            'credit_limits' => [['company_id' => $this->company->id, 'credit_limit' => '100000']]], $this->admin)->id;
        $this->service = $this->documents->create(DocType::named('item'), ['name' => 'INSTALL', 'item_name' => 'Installation', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Services')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Hour')->value('id')], $this->admin)->id;
        $this->cash = (int) DB::table('payment_methods')->where('method_name', 'Cash')->value('id');
    }

    public function test_paid_now_makes_the_payment_and_the_invoice_is_paid(): void
    {
        $invoice = $this->documents->submit($this->invoice('500000', ['paid_now_method_id' => $this->cash]), $this->admin);

        $this->assertSame(['0.000', 'Paid'], [(string) $invoice->refresh()->outstanding_amount, $invoice->status]);
        $payment = $this->payments($invoice)->sole();
        $this->assertSame(['Receive', '500000.000', $invoice->name, 1], [$payment->payment_type, (string) $payment->total_paid, $payment->paid_with, $payment->docstatus->value]);
        $this->assertSame('500000.000', bcadd((string) DB::table('gl_entries')->where(['voucher_type' => 'payment_entry', 'voucher_id' => $payment->id])->sum('debit'), '0', 3));
    }

    public function test_part_paid_now_leaves_the_rest_owed_and_cancelling_the_invoice_cancels_its_payment(): void
    {
        $invoice = $this->documents->submit($this->invoice('500000', ['paid_now_method_id' => $this->cash, 'paid_now_amount' => '200000']), $this->admin);
        $this->assertSame(['300000.000', 'Partly Paid'], [(string) $invoice->refresh()->outstanding_amount, $invoice->status]);

        $this->documents->cancel($invoice, $this->admin);

        $this->assertSame(2, $this->payments($invoice)->sole()->docstatus->value, 'Its own payment was cancelled with it');
        $this->assertSame('Cancelled', $invoice->refresh()->status);
    }

    public function test_another_payment_on_the_invoice_still_blocks_cancelling(): void
    {
        $invoice = $this->documents->submit($this->invoice('500000', ['paid_now_method_id' => $this->cash, 'paid_now_amount' => '200000']), $this->admin);
        $later = $this->documents->submit($this->documents->create(DocType::named('payment_entry'), ['customer_id' => $this->customer,
            'lines' => [['payment_method_id' => $this->cash, 'amount' => '100000']], 'references' => [['reference_name' => $invoice->name]]], $this->admin), $this->admin);

        try {
            $this->documents->cancel($invoice->refresh(), $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame("Payments are allocated to this invoice ({$later->name}). Cancel them first.", $e->errors()['docstatus'][0]);
        }
    }

    public function test_paying_a_supplier_now(): void
    {
        $supplier = $this->documents->create(DocType::named('supplier'), ['name' => 'S-ALI', 'supplier_name' => 'Ali Trading',
            'supplier_group_id' => DB::table('supplier_groups')->where('supplier_group_name', 'Local')->value('id')], $this->admin)->id;
        $bill = $this->documents->submit($this->documents->create(DocType::named('purchase_invoice'), ['supplier_id' => $supplier, 'paid_now_method_id' => $this->cash,
            'items' => [['item_id' => $this->service, 'qty' => '1', 'rate' => '40000', 'expense_account_id' => DB::table('accounts')->where(['company_id' => $this->company->id, 'account_number' => '5700'])->value('id')]]], $this->admin), $this->admin);

        $this->assertSame('Paid', $bill->refresh()->status);
        $this->assertSame('Pay', $this->payments($bill, 'purchase_invoice')->sole()->payment_type);
    }

    public function test_what_is_paid_now_does_not_count_against_the_credit_limit(): void
    {
        $this->assertSame([], app(Approvals::class)->needed($this->invoice('500000', ['paid_now_method_id' => $this->cash]), $this->admin));
        $this->assertNotSame([], app(Approvals::class)->needed($this->invoice('500000', ['paid_now_method_id' => $this->cash, 'paid_now_amount' => '300000']), $this->admin), '200,000 left owed is over 100,000');
    }

    public function test_the_amount_and_method_are_checked(): void
    {
        try {
            $this->invoice('500000', ['paid_now_method_id' => $this->cash, 'paid_now_amount' => '600000']);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('no more than the invoice total', $e->errors()['paid_now_amount'][0]);
        }
        try {
            $this->invoice('500000', ['paid_now_amount' => '100']);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('paid_now_method_id', $e->errors());
        }
    }

    private function invoice(string $rate, array $extra): Document
    {
        return $this->documents->create(DocType::named('sales_invoice'), $extra + ['customer_id' => $this->customer,
            'items' => [['item_id' => $this->service, 'qty' => '1', 'rate' => $rate]]], $this->admin);
    }

    private function payments(Document $invoice, string $type = 'sales_invoice')
    {
        return Document::for(DocType::named('payment_entry'))->newQuery()->where(['paid_with_type' => $type, 'paid_with_id' => $invoice->id])->get();
    }
}
