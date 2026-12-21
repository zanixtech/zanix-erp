<?php

namespace Tests\Feature\Selling;

use App\Documents\DocumentSummary;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Selling\Controllers\SalesInvoiceController;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;

class DocumentSummaryTest extends MetadataTestCase
{
    private const BASE = 'http://acme.zanix.test/next/d';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_an_invoice_shows_its_status_amounts_with_discounts_details_and_timestamps_beside_the_form(): void
    {
        $documents = app(DocumentService::class);
        $customer = $documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        $service = $documents->create(DocType::named('item'), ['name' => 'INSTALL', 'item_name' => 'Installation', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Services')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Hour')->value('id')], $this->admin)->id;
        $list = (int) DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id');
        $documents->create(DocType::named('item_price'), ['item_id' => $service, 'price_list_id' => $list, 'price_list_rate' => '100000'], $this->admin);

        // 3 hours at 100,000 less 10%, due ten days ago; 100,000 paid.
        $invoice = $documents->submit($documents->create(DocType::named('sales_invoice'), ['customer_id' => $customer, 'posting_date' => now()->subDays(40)->toDateString(),
            'due_date' => now()->subDays(10)->toDateString(), 'items' => [['item_id' => $service, 'qty' => '3', 'discount_percentage' => '10']]], $this->admin), $this->admin);
        $payment = $documents->submit($documents->create(DocType::named('payment_entry'), ['customer_id' => $customer, 'posting_date' => now()->toDateString(),
            'lines' => [['payment_method_id' => DB::table('payment_methods')->where('method_name', 'Cash')->value('id'), 'amount' => '100000']],
            'references' => [['reference_name' => $invoice->name]]], $this->admin), $this->admin);

        $summary = app(DocumentSummary::class)->for($invoice->refresh());

        $this->assertSame(['Submitted', 'Partly Paid', 'Overdue by 10 days'], array_column($summary['status'], 'label'));
        $amounts = array_column($summary['amounts'], 'value', 'label');
        $this->assertSame(['IQD 300,000', '−IQD 30,000', 'IQD 270,000', 'IQD 270,000', 'IQD 100,000', 'IQD 170,000'],
            [$amounts['At price list'], $amounts['Line discounts'], $amounts['Total'], $amounts['Grand Total'], $amounts['Paid'], $amounts['Outstanding']]);
        $details = collect($summary['details']);
        $this->assertSame('Jaff Home', $details->firstWhere('label', 'Customer')['value']);
        $this->assertSame('1 line, 3 in all', $details->firstWhere('label', 'Lines')['value']);
        $this->assertSame([$payment->name, 'IQD 100,000 · '.now()->toDateString()], [$details->firstWhere('label', 'Payment')['value'], $details->firstWhere('label', 'Payment')['sub']]);
        $this->assertSame([['Created', 'Acme Admin'], ['Submitted', 'Acme Admin'], ['Last changed', null]], array_map(fn ($t) => [$t['label'], $t['who']], $summary['timeline']));

        // The same panel beside the invoice's form.
        $this->get(self::BASE.'/sales_invoice/'.$invoice->id)->assertInertia(fn (Assert $page) => $page
            ->where('extras.summary.status.2.label', 'Overdue by 10 days')
            ->where('extras.summary.amounts.1.label', 'Line discounts')
            ->where('extras.summary.timeline.0.label', 'Created')
            ->etc());
    }

    public function test_paid_is_only_money_and_a_line_above_its_list_price_does_not_hide_another_lines_discount(): void
    {
        $documents = app(DocumentService::class);
        $customer = $documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        $service = $documents->create(DocType::named('item'), ['name' => 'INSTALL', 'item_name' => 'Installation', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Services')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Hour')->value('id')], $this->admin)->id;
        $documents->create(DocType::named('item_price'), ['item_id' => $service, 'price_list_id' => DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id'),
            'price_list_rate' => '100000'], $this->admin);

        // 3 hours less 10% (30,000 off) and 1 hour at 120,000, above the list (no discount, not −20,000).
        $invoice = $documents->submit($documents->create(DocType::named('sales_invoice'), ['customer_id' => $customer, 'posting_date' => now()->toDateString(),
            'items' => [['item_id' => $service, 'qty' => '3', 'discount_percentage' => '10'], ['item_id' => $service, 'qty' => '1', 'rate' => '120000']]], $this->admin), $this->admin);
        // 1 hour of the first line returned (90,000 off the invoice), then 100,000 paid.
        $return = app(SalesInvoiceController::class)->makeReturn($invoice, $this->admin);
        $rows = $documents->rows($return, 'items');
        $documents->submit($documents->update($return, ['items' => [['id' => $rows->first()->id, 'item_id' => $service, 'qty' => '1']]], $this->admin), $this->admin);
        $documents->submit($documents->create(DocType::named('payment_entry'), ['customer_id' => $customer, 'posting_date' => now()->toDateString(),
            'lines' => [['payment_method_id' => DB::table('payment_methods')->where('method_name', 'Cash')->value('id'), 'amount' => '100000']],
            'references' => [['reference_name' => $invoice->name]]], $this->admin), $this->admin);

        $amounts = array_column(app(DocumentSummary::class)->for($invoice->refresh())['amounts'], 'value', 'label');

        $this->assertSame(['At price list', 'Line discounts', 'Total', 'Grand Total', 'Returned', 'Paid', 'Outstanding'], array_keys($amounts));
        $this->assertSame(['IQD 420,000', '−IQD 30,000', 'IQD 390,000', 'IQD 390,000', '−IQD 90,000', 'IQD 100,000', 'IQD 200,000'], array_values($amounts));
    }

    public function test_a_foreign_currency_invoice_shows_its_amount_in_the_company_currency_with_its_decimals(): void
    {
        $documents = app(DocumentService::class);
        $customer = $documents->create(DocType::named('customer'), ['name' => 'C-USD', 'phone' => self::uniquePhone(), 'customer_name' => 'Dollar Buyer',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        $service = $documents->create(DocType::named('item'), ['name' => 'INSTALL', 'item_name' => 'Installation', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Services')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Hour')->value('id')], $this->admin)->id;
        $invoice = $documents->create(DocType::named('sales_invoice'), ['customer_id' => $customer, 'posting_date' => now()->toDateString(),
            'currency_id' => $this->currencyId('USD'), 'conversion_rate' => '1470', 'items' => [['item_id' => $service, 'qty' => '30', 'rate' => '10.5']]], $this->admin);

        $details = collect(app(DocumentSummary::class)->for($invoice->refresh())['details']);
        $this->assertSame('IQD 463,050 (rate 1470)', $details->firstWhere('label', 'In company currency')['value']);
        $this->assertSame('1 line, 30 in all', $details->firstWhere('label', 'Lines')['value']);
        $this->assertSame('USD 315.00', collect(app(DocumentSummary::class)->for($invoice)['amounts'])->firstWhere('label', 'Grand Total')['value']);
    }

    public function test_records_without_a_customer_or_lines_have_no_panel(): void
    {
        $item = Document::for(DocType::named('item'))->newQuery()->create(['name' => 'X', 'item_name' => 'X', 'item_group_id' => DB::table('item_groups')->value('id'),
            'stock_uom_id' => DB::table('uoms')->value('id')]);

        $this->assertFalse(DocumentSummary::applies(Document::for(DocType::named('item'))->newQuery()->findOrFail($item->id)));
        $this->get(self::BASE.'/item/'.$item->id)->assertInertia(fn (Assert $page) => $page->where('extras.summary', null)->etc());
    }
}
