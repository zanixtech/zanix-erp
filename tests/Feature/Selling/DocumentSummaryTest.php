<?php

namespace Tests\Feature\Selling;

use App\Documents\DocumentSummary;
use App\Filament\App\Pages\Documents\EditDocument;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Metadata\MetadataTestCase;

class DocumentSummaryTest extends MetadataTestCase
{
    public function test_an_invoice_shows_its_status_amounts_with_discounts_details_and_timestamps_beside_the_form(): void
    {
        $documents = app(DocumentService::class);
        $customer = $documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'customer_name' => 'Jaff Home',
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

        Livewire::test(EditDocument::class, ['doctype' => 'sales_invoice', 'id' => $invoice->id])
            ->assertSee('Amounts')->assertSee('Line discounts')->assertSee('Overdue by 10 days')->assertSee('Timestamps');
    }

    public function test_a_foreign_currency_invoice_shows_its_amount_in_the_company_currency_with_its_decimals(): void
    {
        $documents = app(DocumentService::class);
        $customer = $documents->create(DocType::named('customer'), ['name' => 'C-USD', 'customer_name' => 'Dollar Buyer',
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
        Livewire::test(EditDocument::class, ['doctype' => 'item', 'id' => $item->id])->assertDontSee('Timestamps');
    }
}
