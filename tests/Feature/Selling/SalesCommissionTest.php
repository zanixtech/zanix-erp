<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Reports\Selling\SalesCommissionReport;
use App\Selling\Controllers\SalesInvoiceController;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class SalesCommissionTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $customer;

    private int $service;

    private int $karwan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->karwan = $this->documents->create(DocType::named('sales_person'), ['person_name' => 'Karwan', 'commission_rate' => '5'], $this->admin)->id;
        $this->customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home', 'sales_person_id' => $this->karwan,
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        $this->service = $this->documents->create(DocType::named('item'), ['name' => 'INSTALL', 'item_name' => 'Installation', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Services')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Hour')->value('id')], $this->admin)->id;
    }

    public function test_the_customers_salesperson_earns_their_rate_and_returns_take_it_back(): void
    {
        $invoice = $this->sell('400000');
        $this->assertSame([$this->karwan, '5.000000000', '20000.000'], [(int) $invoice->sales_person_id, (string) $invoice->commission_rate, (string) $invoice->total_commission]);

        $return = app(SalesInvoiceController::class)->makeReturn($invoice, $this->admin);
        $row = $this->documents->rows($return, 'items')->first();
        $this->documents->submit($this->documents->update($return, ['items' => [['id' => $row->id, 'item_id' => $this->service, 'qty' => '0.25']]], $this->admin), $this->admin);

        $this->sell('100000', ['commission_rate' => '10']);

        $row = $this->report()->rows[0];
        $this->assertSame(['Karwan', '2', '500000.000', '100000.000', '400000.000', '25000.000'], [$row['person'], $row['invoices'], $row['sales'], $row['returns'], $row['net'], $row['commission']],
            '20,000 − 5% of the 100,000 returned, + 10% of 100,000');
    }

    public function test_the_invoice_form_shows_the_customers_salesperson_as_soon_as_the_customer_is_chosen(): void
    {
        $fields = collect($this->withoutVite()->get('http://acme.zanix.test/next/d/sales_invoice/new')->inertiaProps('layout'))
            ->flatMap(fn (array $tab) => collect($tab['sections'])->flatMap(fn (array $section) => collect($section['columns'])->flatten(1)));
        $this->assertSame('customer_id.sales_person_id', $fields->firstWhere('name', 'sales_person_id')['fetchFrom'] ?? null);

        $this->getJson('http://acme.zanix.test/next/d/sales_invoice/fetch/customer_id?value='.$this->customer)->assertOk()
            ->assertJsonFragment(['name' => 'sales_person_id', 'value' => (string) $this->karwan, 'label' => 'Karwan']);
    }

    public function test_only_paid_invoices_when_asked(): void
    {
        $this->sell('400000');
        $this->sell('100000', ['paid_now_method_id' => DB::table('payment_methods')->where('method_name', 'Cash')->value('id')]);

        $this->assertSame('5000.000', $this->report(['paid_only' => true])->rows[0]['commission']);
    }

    public function test_the_rate_is_checked(): void
    {
        try {
            $this->sell('1000', ['commission_rate' => '150']);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('commission_rate', $e->errors());
        }
    }

    private function sell(string $rate, array $extra = []): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), $extra + ['customer_id' => $this->customer,
            'items' => [['item_id' => $this->service, 'qty' => '1', 'rate' => $rate]]], $this->admin), $this->admin);
    }

    private function report(array $filters = [])
    {
        return app(SalesCommissionReport::class)->run($filters + ['company_id' => $this->company->id, 'from_date' => now()->startOfYear()->toDateString(), 'to_date' => now()->endOfYear()->toDateString()], $this->admin);
    }
}
