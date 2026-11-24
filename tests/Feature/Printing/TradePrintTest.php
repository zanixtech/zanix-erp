<?php

namespace Tests\Feature\Printing;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Printing\PrintContext;
use App\Printing\PrintRenderer;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\AccountingTestCase;

class TradePrintTest extends AccountingTestCase
{
    private DocumentService $documents;

    private int $customer;

    private int $fan;

    private int $install;

    protected function setUp(): void
    {
        parent::setUp();
        $this->documents = app(DocumentService::class);
        $this->company->update(['tax_id' => '300-111-222']);
        $this->customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'customer_name' => 'Jaff Home', 'tax_id' => '400-555-666',
            'address' => "60m Street\nErbil", 'phone' => '0750 111 2233', 'customer_group_id' => DB::table('customer_groups')->value('id')], $this->admin)->id;
        $this->fan = $this->item('FAN-01', 'Ceiling fan');
        $this->install = $this->item('INSTALL', 'Installation');
    }

    public function test_an_invoice_prints_what_the_customer_needs_and_nothing_internal(): void
    {
        $this->company->forceFill(['taxes_enabled' => true])->save();
        $this->documents->create(DocType::named('tax_template'), ['template_name' => 'Sales tax', 'company_id' => $this->company->id, 'tax_type' => 'Sales', 'is_default' => true,
            'taxes' => [['account_id' => $this->account('2140')->id, 'rate' => '10', 'description' => 'Sales tax 10%']]], $this->admin);
        $this->documents->create(DocType::named('item_price'), ['item_id' => $this->fan, 'price_list_rate' => '100000',
            'price_list_id' => DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id')], $this->admin);
        $invoice = $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), [
            'customer_id' => $this->customer, 'posting_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(),
            'paid_now_method_id' => DB::table('payment_methods')->where('method_name', 'Cash')->value('id'), 'paid_now_amount' => '100000',
            'items' => [['item_id' => $this->fan, 'qty' => '2', 'discount_percentage' => '10'], ['item_id' => $this->install, 'qty' => '1', 'rate' => '20000']],
        ], $this->admin), $this->admin);

        $html = app(PrintRenderer::class)->html($invoice->refresh(), null, 'en');

        foreach (['Acme Trading', '300-111-222', 'Sales Invoice', $invoice->name, 'Jaff Home', '60m Street<br />', 'Erbil', '0750 111 2233', '400-555-666',
            'Ceiling fan', 'FAN-01', 'Installation', '2 Piece', 'Price List Rate', '100,000', '10%', '90,000', '180,000', '200,000', 'Sales tax 10%', '20,000', 'IQD 220,000', 'Balance due', 'IQD 120,000', 'two hundred twenty thousand', 'Received by'] as $text) {
            $this->assertStringContainsString($text, $html, "Prints {$text}");
        }
        foreach (['Cost Center', 'Conversion Factor', 'Income Account', 'Manager Approval', 'Loyalty Points', 'Update Stock', 'Draft'] as $text) {
            $this->assertStringNotContainsString($text, $html, "Leaves out {$text}");
        }
    }

    public function test_the_balance_before_an_invoice_follows_posting_dates_not_when_it_was_typed_in(): void
    {
        $sell = fn (int $daysAgo, string $rate) => $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), [
            'customer_id' => $this->customer, 'posting_date' => now()->subDays($daysAgo)->toDateString(), 'items' => [['item_id' => $this->install, 'qty' => '1', 'rate' => $rate]],
        ], $this->admin), $this->admin);
        $sell(10, '1000');
        $invoice = $sell(5, '2000');
        $sell(20, '4000'); // typed in last, dated before both
        $sell(1, '8000');  // after it

        $party = app(PrintContext::class)->build($invoice->refresh(), 'en')['party'];

        $this->assertSame(['5000.000', '7000.000', 'IQD'], [$party['balance_before_raw'], $party['balance_after_raw'], $party['balance_currency']]);
        $this->assertSame(['5,000', '7,000'], [$party['balance_before'], $party['balance_after']]);
    }

    public function test_a_foreign_currency_draft_prints_in_its_own_currency(): void
    {
        $usd = $this->currencyId('USD');
        $invoice = $this->documents->create(DocType::named('quotation'), ['customer_id' => $this->customer, 'posting_date' => now()->toDateString(), 'currency_id' => $usd, 'conversion_rate' => '1470',
            'items' => [['item_id' => $this->fan, 'qty' => '1', 'rate' => '85.5']]], $this->admin);

        $html = app(PrintRenderer::class)->html($invoice->refresh(), null, 'en');

        foreach (['Quotation', 'Draft', 'USD 85.50', '1,470', 'eighty-five US dollars and fifty cents'] as $text) {
            $this->assertStringContainsString($text, $html, "Prints {$text}");
        }
        $this->assertStringNotContainsString('Balance due', $html, 'A quotation owes nothing');
        $this->assertStringNotContainsString('dinar', $html, 'In words in dollars, not the company\'s dinars');
    }

    public function test_other_records_keep_the_standard_format_without_empty_sections(): void
    {
        $item = Document::for(DocType::named('item'))->newQuery()->findOrFail($this->fan);

        $html = app(PrintRenderer::class)->html($item, null, 'en');

        $this->assertStringContainsString('Ceiling fan', $html);
        $this->assertStringNotContainsString('<h2 class="zx-section">Description</h2>', $html, 'An empty section prints no heading');
    }

    public function test_the_company_address_prints_and_the_total_can_also_show_in_a_second_currency(): void
    {
        $this->company->update(['address' => "Gulan Street\nErbil", 'phone' => '0750 999 8877', 'email' => 'sales@acme.example']);
        $invoice = $this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $this->customer, 'posting_date' => now()->toDateString(),
            'items' => [['item_id' => $this->install, 'qty' => '1', 'rate' => '220000']]], $this->admin);

        $html = app(PrintRenderer::class)->html($invoice->refresh(), null, 'en', alsoIn: 'USD');
        foreach (['Gulan Street<br />', '0750 999 8877 · sales@acme.example', 'No IQD → USD rate on or before'] as $text) {
            $this->assertStringContainsString($text, $html, "Prints {$text}");
        }

        $this->documents->create(DocType::named('currency_exchange'), ['rate_date' => now()->subDay()->toDateString(), 'from_currency_id' => $this->currencyId('USD'),
            'to_currency_id' => $this->currencyId('IQD'), 'exchange_rate' => '1470'], $this->admin);
        $html = app(PrintRenderer::class)->html($invoice->refresh(), null, 'en', alsoIn: 'USD');
        $this->assertStringContainsString('About USD 149.66 (1 USD = 1,470 IQD), for reference', $html);
        $this->assertStringNotContainsString('About', app(PrintRenderer::class)->html($invoice, null, 'en'), 'Only when asked');
        $this->assertSame('220000.000', (string) $invoice->refresh()->grand_total, 'Nothing saved changes');

        $this->get('http://acme.zanix.test/print/sales_invoice/'.$invoice->id.'?format=standard&also=USD')->assertOk()->assertSee('About USD 149.66');
    }

    private function item(string $code, string $name): int
    {
        return $this->documents->create(DocType::named('item'), ['name' => $code, 'item_name' => $name, 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
    }
}
