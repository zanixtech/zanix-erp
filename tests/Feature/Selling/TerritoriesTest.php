<?php

namespace Tests\Feature\Selling;

use App\Crm\Controllers\LeadController;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Reports\Selling\AccountsReceivableReport;
use App\Reports\Selling\SalesByTerritoryReport;
use App\Selling\Controllers\SalesInvoiceController;
use App\Selling\SellingChain;
use App\Selling\Territories;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class TerritoriesTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $erbil;

    private int $zone;

    private int $slemani;

    private int $cosmetics;

    private int $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->documents = app(DocumentService::class);

        $root = (int) DB::table('territories')->where('territory_name', 'All Territories')->value('id');
        $this->erbil = $this->territory('Erbil', $root, true);
        $this->zone = $this->territory('Erbil Zone 1', $this->erbil);
        $this->slemani = $this->territory('Slemani', $root);
        $this->cosmetics = $this->documents->create(DocType::named('customer_group'), ['customer_group_name' => 'Cosmetics',
            'parent_customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'All Customer Groups')->value('id')], $this->admin)->id;
        $this->service = $this->documents->create(DocType::named('item'), ['name' => 'INSTALL', 'item_name' => 'Installation', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Services')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Hour')->value('id')], $this->admin)->id;
    }

    public function test_a_company_starts_with_the_root_territory(): void
    {
        $this->assertSame([null, true], [DB::table('territories')->where('territory_name', 'All Territories')->value('parent_territory_id'),
            (bool) DB::table('territories')->where('territory_name', 'All Territories')->value('is_group')]);
    }

    public function test_customers_of_the_same_group_are_told_apart_by_territory(): void
    {
        $inZone = $this->customer('C-1', $this->zone);
        $inSlemani = $this->customer('C-2', $this->slemani);
        $noTerritory = $this->customer('C-3');

        $this->assertSame([$this->zone, $this->slemani, 0], [(int) DB::table('customers')->find($inZone)->territory_id, (int) DB::table('customers')->find($inSlemani)->territory_id,
            (int) DB::table('customers')->find($noTerritory)->territory_id], 'The territory is optional');
        $this->assertSame(['C-1'], DB::table('customers')->where(['customer_group_id' => $this->cosmetics, 'territory_id' => $this->zone])->pluck('name')->all());
    }

    public function test_the_tree_stays_a_tree(): void
    {
        $this->assertInvalid(fn () => $this->territory('Street 60', $this->zone), 'parent_territory_id', 'The parent must be a group territory.');

        $erbil = DocType::named('territory')->newDocumentQuery()->find($this->erbil);
        $this->assertInvalid(fn () => $this->documents->update($erbil, ['parent_territory_id' => $this->erbil], $this->admin),
            'parent_territory_id', 'This would put the territory inside itself. Choose a parent outside it.');
        $this->assertInvalid(fn () => $this->documents->update($erbil, ['is_group' => false], $this->admin),
            'is_group', 'This territory still holds others, so it must stay a group. Move them first.');
        $this->assertInvalid(fn () => $this->territory('Erbil'), 'territory_name');
    }

    public function test_documents_always_take_the_customers_territory(): void
    {
        $customer = $this->customer('C-1', $this->zone);

        $quotation = $this->documents->submit($this->documents->create(DocType::named('quotation'), ['customer_id' => $customer, 'company_id' => $this->company->id,
            'items' => [['item_id' => $this->service, 'qty' => '1', 'rate' => '1000']]], $this->admin), $this->admin);
        $this->assertSame($this->zone, (int) $quotation->territory_id);

        // Not chosen per document: another territory sent with the order is replaced by the customer's, and the chain carries it.
        $order = $this->documents->create(DocType::named('sales_order'), ['customer_id' => $customer, 'company_id' => $this->company->id, 'territory_id' => $this->slemani,
            'items' => [['item_id' => $this->service, 'qty' => '1', 'rate' => '1000']]], $this->admin);
        $this->assertSame($this->zone, (int) $order->territory_id);
        $order = $this->documents->submit($order, $this->admin);
        $invoice = $this->documents->submit(app(SellingChain::class)->make($order, 'sales_invoice', $this->admin, fn ($r) => SellingChain::left($r, 'billed_qty')), $this->admin);
        $this->assertSame($this->zone, (int) $invoice->territory_id);

        // The customer moves to Slemani: a return still counts in the territory of the sale it returns.
        $this->documents->update(Document::for(DocType::named('customer'))->newQuery()->findOrFail($customer), ['territory_id' => $this->slemani], $this->admin);
        $return = app(SalesInvoiceController::class)->makeReturn($invoice, $this->admin);
        $this->assertSame($this->zone, (int) $return->territory_id, 'A return counts in its invoice\'s territory');
        $this->assertSame($this->slemani, (int) $this->sell($customer, '1000')->territory_id, 'New sales take the new territory');
    }

    public function test_the_form_shows_the_customers_territory_as_soon_as_the_customer_is_chosen(): void
    {
        $customer = $this->customer('C-1', $this->zone);
        $app = 'http://acme.zanix.test/next/d/';

        foreach (['sales_invoice', 'quotation', 'sales_order', 'delivery_note'] as $doctype) {
            $fields = collect($this->withoutVite()->get($app.$doctype.'/new')->inertiaProps('layout'))
                ->flatMap(fn (array $tab) => collect($tab['sections'])->flatMap(fn (array $section) => collect($section['columns'])->flatten(1)));
            $this->assertSame('customer_id.territory_id', $fields->firstWhere('name', 'territory_id')['fetchFrom'] ?? null, $doctype);

            $this->getJson($app.$doctype.'/fetch/customer_id?value='.$customer)->assertOk()
                ->assertJsonFragment(['name' => 'territory_id', 'value' => (string) $this->zone, 'label' => 'Erbil Zone 1']);
        }

        $this->getJson($app.'quotation/fetch/customer_id?value=')->assertExactJson([['name' => 'territory_id', 'value' => null, 'label' => null]]);
        $this->getJson($app.'sales_invoice/fetch/company_id?value=1')->assertExactJson([], 'Nothing is filled from the company');
        $this->getJson($app.'sales_invoice/fetch/posting_date?value=1')->assertNotFound();
    }

    public function test_documents_saved_without_a_territory_take_it_when_their_customer_gets_one(): void
    {
        $customer = $this->customer('C-1');
        $other = $this->customer('C-2');
        $old = $this->sell($customer, '1000');
        $chosen = $this->sell($customer, '1000');
        DB::table('sales_invoices')->where('id', $chosen->id)->update(['territory_id' => $this->slemani]); // e.g. imported from ERPNext with its own
        $others = $this->sell($other, '1000');
        $this->assertNull($old->territory_id);

        $this->documents->update(Document::for(DocType::named('customer'))->newQuery()->findOrFail($customer), ['territory_id' => $this->zone], $this->admin);

        $this->assertSame([$this->zone, $this->slemani, null], [(int) $old->refresh()->territory_id, (int) $chosen->refresh()->territory_id, $others->refresh()->territory_id],
            'Its invoice without one takes it; one that has a territory keeps it; other customers\' invoices are left alone');

        DB::table('customers')->where('id', $other)->update(['territory_id' => $this->erbil]); // e.g. set before this release
        $this->assertSame(1, Territories::fillFromCustomers());
        $this->assertSame($this->erbil, (int) $others->refresh()->territory_id);
    }

    public function test_the_sales_invoice_list_shows_the_territory(): void
    {
        $this->sell($this->customer('C-1', $this->zone), '1000');

        $list = $this->withoutVite()->get('http://acme.zanix.test/next/d/sales_invoice')->inertiaProps('list');
        $at = collect($list['columns'])->search(fn (array $c) => $c['key'] === 'territory_id');
        $this->assertNotFalse($at, 'A Territory column');
        $this->assertStringContainsString('Erbil Zone 1', json_encode($list['rows'][0]['cells'][$at], JSON_UNESCAPED_UNICODE));
    }

    public function test_a_pricing_rule_for_a_territory_covers_its_zones_only(): void
    {
        $this->documents->create(DocType::named('pricing_rule'), ['title' => 'Erbil 10%', 'company_id' => $this->company->id, 'applies_to' => 'Selling',
            'apply_on' => 'All Items', 'rule_type' => 'Discount %', 'discount_percentage' => '10', 'territory_id' => $this->erbil], $this->admin);
        $this->documents->create(DocType::named('item_price'), ['item_id' => $this->service, 'price_list_rate' => '1000',
            'price_list_id' => DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id')], $this->admin);

        $this->assertSame('900.000', (string) $this->rows($this->sell($this->customer('C-1', $this->zone), null, submit: false))->first()->rate, 'A zone inside Erbil');
        $this->assertSame('1000.000', (string) $this->rows($this->sell($this->customer('C-2', $this->slemani), null, submit: false))->first()->rate);
        $this->assertSame('1000.000', (string) $this->rows($this->sell($this->customer('C-3'), null, submit: false))->first()->rate);
    }

    public function test_a_lead_passes_its_territory_to_its_customer(): void
    {
        $lead = $this->documents->create(DocType::named('lead'), ['lead_name' => 'Sara Ahmed', 'organisation' => 'Sara Cosmetics', 'phone' => '07501234567', 'company_id' => $this->company->id,
            'territory_id' => $this->zone], $this->admin);

        $lead = app(LeadController::class)->makeCustomer($lead, $this->admin);
        $this->assertSame($this->zone, (int) DB::table('customers')->where('id', $lead->customer_id)->value('territory_id'));
    }

    public function test_sales_by_territory_with_its_zones(): void
    {
        $zoneCustomer = $this->customer('C-1', $this->zone);
        $this->sell($zoneCustomer, '300000');
        $this->sell($this->customer('C-2', $this->slemani), '200000');
        $this->sell($this->customer('C-3'), '50000');
        $this->sell($zoneCustomer, '999', submit: false); // drafts don't count
        $this->documents->submit($this->documents->create(DocType::named('quotation'), ['customer_id' => $zoneCustomer, 'company_id' => $this->company->id,
            'items' => [['item_id' => $this->service, 'qty' => '1', 'rate' => '400000']]], $this->admin), $this->admin);

        $rows = collect($this->report()->rows)->keyBy('territory');
        $this->assertSame(['Erbil Zone 1', 'Slemani', 'No territory'], $rows->keys()->all());
        $this->assertSame(['400000.000', '1', '300000.000', '300000.000'], [$rows['Erbil Zone 1']['quotations'], $rows['Erbil Zone 1']['invoices'], $rows['Erbil Zone 1']['invoiced'], $rows['Erbil Zone 1']['net']]);

        $this->assertSame(['Erbil Zone 1'], array_column($this->report(['territory_id' => $this->erbil])->rows, 'territory'), 'Erbil includes its zones');
    }

    public function test_receivables_for_a_territory(): void
    {
        $this->sell($this->customer('C-1', $this->zone), '300000');
        $this->sell($this->customer('C-2', $this->slemani), '200000');

        $result = app(AccountsReceivableReport::class)->run(['company_id' => $this->company->id, 'territory_id' => $this->erbil, 'summary' => true], $this->admin);
        $this->assertSame([['C-1 · C-1 shop', '300000.000']], array_map(fn ($r) => [$r['party'], $r['outstanding']], $result->rows));
    }

    private function territory(string $name, ?int $parent = null, bool $group = false): int
    {
        return $this->documents->create(DocType::named('territory'), ['territory_name' => $name, 'parent_territory_id' => $parent, 'is_group' => $group], $this->admin)->id;
    }

    private function customer(string $code, ?int $territory = null): int
    {
        return $this->documents->create(DocType::named('customer'), ['name' => $code, 'phone' => self::uniquePhone(), 'customer_name' => "{$code} shop", 'customer_group_id' => $this->cosmetics,
            'territory_id' => $territory], $this->admin)->id;
    }

    /** A sales invoice for one hour of service; no rate: the price list's. */
    private function sell(int $customer, ?string $rate, bool $submit = true): Document
    {
        $invoice = $this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $customer, 'company_id' => $this->company->id,
            'items' => [array_filter(['item_id' => $this->service, 'qty' => '1', 'rate' => $rate])]], $this->admin);

        return $submit ? $this->documents->submit($invoice, $this->admin) : $invoice;
    }

    private function rows(Document $document)
    {
        return $this->documents->rows($document, 'items');
    }

    private function report(array $filters = [])
    {
        return app(SalesByTerritoryReport::class)->run($filters + ['company_id' => $this->company->id,
            'from_date' => now()->startOfYear()->toDateString(), 'to_date' => now()->endOfYear()->toDateString()], $this->admin);
    }

    private function assertInvalid(callable $action, string $field, ?string $message = null): void
    {
        try {
            $action();
            $this->fail("Expected an error on {$field}");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
            if ($message) {
                $this->assertSame($message, $e->errors()[$field][0]);
            }
        }
    }
}
