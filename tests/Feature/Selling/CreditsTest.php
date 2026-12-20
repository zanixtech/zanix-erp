<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Reports\Selling\AccountsReceivableReport;
use App\Selling\Controllers\SalesInvoiceController;
use App\Selling\Credits;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class CreditsTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $customer;

    private int $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        $this->service = $this->documents->create(DocType::named('item'), ['name' => 'INSTALL', 'item_name' => 'Installation', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Services')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Hour')->value('id')], $this->admin)->id;
    }

    public function test_an_advance_and_return_credit_settle_a_later_invoice_oldest_first(): void
    {
        $advance = $this->pay('50000');
        $returned = $this->sell('30000');
        $return = $this->documents->submit(app(SalesInvoiceController::class)->makeReturn($returned, $this->admin), $this->admin); // 30,000 credit: the invoice was unpaid, so it is used there
        $this->pay('20000'); // a second advance

        $invoice = $this->sell('60000');
        $glBefore = DB::table('gl_entries')->count();
        app(Credits::class)->apply($invoice);

        $this->assertSame(['0.000', 'Paid'], [(string) $invoice->refresh()->outstanding_amount, $invoice->status]);
        $this->assertSame([['50000.000', $advance->name], ['10000.000', DB::table('payment_entries')->where('id', '!=', $advance->id)->value('name')]],
            $this->documents->rows($invoice, 'advances')->map(fn ($r) => [(string) $r->amount, $r->source_name])->all(), 'Oldest first, only what is owed');
        $this->assertSame($glBefore, DB::table('gl_entries')->count(), 'Nothing is posted: the money was already on the customer\'s account');
        $this->assertSame('0.000', (string) $return->refresh()->credit_used, 'The return\'s credit went to its own invoice');

        $report = app(AccountsReceivableReport::class)->run(['company_id' => $this->company->id], $this->admin);
        $this->assertSame('-10000.000', $report->totals['outstanding'], '10,000 of the second advance is left');
    }

    public function test_cancelling_either_side_gives_the_amount_back(): void
    {
        $advance = $this->pay('50000');
        $first = $this->sell('30000');
        app(Credits::class)->apply($first);
        $second = $this->sell('30000');
        app(Credits::class)->apply($second);
        $this->assertSame(['0.000', '10000.000', '50000.000'], [(string) $first->refresh()->outstanding_amount, (string) $second->refresh()->outstanding_amount, (string) $advance->refresh()->advance_used]);

        $this->documents->cancel($first, $this->admin);
        $this->assertSame('20000.000', (string) $advance->refresh()->advance_used, 'The cancelled invoice gives its 30,000 back');

        $this->documents->cancel($advance, $this->admin);
        $this->assertSame(['30000.000', 'Unpaid'], [(string) $second->refresh()->outstanding_amount, $second->status], 'The cancelled payment takes its advance back');
        $this->assertSame(0, DB::table('credit_allocations')->count());

        $amended = $this->documents->amend($first->refresh(), $this->admin);
        $this->assertCount(0, $this->documents->rows($amended, 'advances'), 'An amended invoice starts without the old allocations');
    }

    public function test_the_action_shows_only_when_there_is_something_to_use(): void
    {
        $invoice = $this->sell('30000');
        $this->withoutVite();
        $url = 'http://acme.zanix.test/next/d/sales_invoice/'.$invoice->id;
        $this->assertNotContains('useCredit', array_column($this->get($url)->inertiaProps('actions'), 'name'));
        $this->post($url.'/actions/useCredit')->assertNotFound();
        try {
            app(Credits::class)->apply($invoice);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('has no advance or credit left', $e->errors()['docstatus'][0]);
        }

        $this->pay('10000');
        $this->assertContains('useCredit', array_column($this->get($url)->inertiaProps('actions'), 'name'));
        $this->post($url.'/actions/useCredit')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['20000.000', 'Partly Paid'], [(string) $invoice->refresh()->outstanding_amount, $invoice->status]);
    }

    public function test_an_advance_to_a_supplier_settles_their_invoice(): void
    {
        $supplier = $this->documents->create(DocType::named('supplier'), ['name' => 'S-ALI', 'supplier_name' => 'Ali Trading',
            'supplier_group_id' => DB::table('supplier_groups')->where('supplier_group_name', 'Local')->value('id')], $this->admin)->id;
        $this->documents->submit($this->documents->create(DocType::named('payment_entry'), ['payment_type' => 'Pay', 'supplier_id' => $supplier,
            'lines' => [['payment_method_id' => DB::table('payment_methods')->where('method_name', 'Cash')->value('id'), 'amount' => '25000']]], $this->admin), $this->admin);
        $bill = $this->documents->submit($this->documents->create(DocType::named('purchase_invoice'), ['supplier_id' => $supplier,
            'items' => [['item_id' => $this->service, 'qty' => '1', 'rate' => '40000',
                'expense_account_id' => DB::table('accounts')->where(['company_id' => $this->company->id, 'root_type' => 'Expense', 'is_group' => false])->orderBy('id')->value('id')]]], $this->admin), $this->admin);

        app(Credits::class)->apply($bill);

        $this->assertSame(['15000.000', 'Partly Paid'], [(string) $bill->refresh()->outstanding_amount, $bill->status]);
    }

    private function pay(string $amount): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('payment_entry'), ['customer_id' => $this->customer,
            'lines' => [['payment_method_id' => DB::table('payment_methods')->where('method_name', 'Cash')->value('id'), 'amount' => $amount]]], $this->admin), $this->admin);
    }

    private function sell(string $rate): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $this->customer,
            'items' => [['item_id' => $this->service, 'qty' => '1', 'rate' => $rate]]], $this->admin), $this->admin);
    }
}
