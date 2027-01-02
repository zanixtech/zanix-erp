<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use App\Selling\SellingChain;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metadata\MetadataTestCase;

/** The quotation list in its own design (Aga, 2027-01-02). */
class QuotationListTest extends MetadataTestCase
{
    private const LIST = 'http://acme.zanix.test/next/d/quotation';

    private DocumentService $documents;

    private int $customer;

    private int $service;

    /** @var array<string, Document> */
    private array $offers = [];

    private Document $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->documents = app(DocumentService::class);
        $this->customer = $this->create('customer', ['name' => 'C-K', 'customer_name' => 'Karwan Market', 'phone' => '07501234567',
            'customer_group_id' => DB::table('customer_groups')->where('is_group', false)->value('id')])->id;
        $this->service = $this->create('item', ['name' => 'SRV', 'item_name' => 'Delivery', 'is_stock_item' => false, 'item_group_id' => DB::table('item_groups')->where('is_group', false)->value('id'),
            'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')])->id;
    }

    public function test_an_empty_list_says_how_to_start(): void
    {
        $this->assertFalse($this->props()['list']['any']);
        $this->make();
        $this->assertTrue($this->props('?q=nothing-like-this')['list']['any']);
    }

    public function test_tabs_totals_rows_and_search(): void
    {
        $this->make();
        $props = $this->props();
        $this->assertSame(['all' => 9, 'drafts' => 1, 'waiting' => 2, 'yes' => 1, 'expired' => 1, 'no' => 1, 'done' => 2], $props['list']['tabs']);
        $this->assertSame([['code' => 'IQD', 'amount' => '5,000']], $props['list']['sum'], 'Only those waiting');
        $this->assertSame([], $this->props('?tab=expired')['list']['sum']);
        foreach (['drafts' => 'draft', 'yes' => 'yes', 'expired' => 'expired', 'no' => 'no'] as $tab => $name) {
            $this->assertSame([$this->offers[$name]->id], array_column($this->props('?tab='.$tab)['list']['rows'], 'id'));
        }

        $rows = collect($props['list']['rows'])->keyBy('id');
        $of = fn (string $name, string ...$keys) => array_map(fn ($key) => $rows[$this->offers[$name]->id][$key], $keys);
        $step = fn (string $name) => $rows[$this->offers[$name]->id]['action']['name'] ?? null;
        $this->assertSame(['New shop A', 'waiting', 3, 'IQD 2,000'], $of('soon', 'customer', 'status', 'daysLeft', 'total'));
        $this->assertSame(['Karwan Market', 'waiting', null], $of('waiting', 'customer', 'status', 'daysLeft'));
        $this->assertSame(['invoiced', $this->invoice->name], $of('invoiced', 'status', 'about'));
        $this->assertSame('ordered', $of('ordered', 'status')[0]);
        $this->assertSame(['no', 'Price too high'], $of('no', 'status', 'about'));
        $this->assertSame(['continue', 'answer', 'invoice', 'renew', null, null, null], array_map($step, ['draft', 'waiting', 'yes', 'expired', 'no', 'invoiced', 'cancelled']));

        $this->assertSame([$this->offers['soon']->id], array_column($this->props('?q=new+shop')['list']['rows'], 'id'));
        $this->assertSame([$this->offers['soon']->id], array_column($this->props('?q=07705')['list']['rows'], 'id'));
        $this->assertCount(8, $this->props('?q=karwan')['list']['rows']);
        $this->assertSame(['posting_date__from', 'posting_date__until'], array_slice(array_column($props['filters'], 'name'), 0, 2));
    }

    public function test_the_export_and_who_may_see_it(): void
    {
        $this->make();
        $lines = array_map(fn ($line) => str_getcsv($line), explode("\n", trim(substr($this->get(self::LIST.'/export?tab=no')->assertOk()->streamedContent(), 3))));
        $this->assertSame(['Quotation', 'Date', 'Customer', 'Good until', 'Currency', 'Total', 'Status', 'Invoice, order or reason'], $lines[0]);
        $this->assertSame(['Karwan Market', '1000.000', 'Said no', 'Price too high'], [$lines[1][2], $lines[1][5], $lines[1][6], $lines[1][7]]);
        $this->post(self::LIST.'/columns', ['columns' => ['status', 'refused_reason']])->assertRedirect();
        $this->assertSame([['status'], ['refused_reason']], [$this->props()['list']['own'], array_column($this->props()['list']['columns'], 'key')]);

        $role = app(RoleManager::class)->create('Reader');
        app(RoleManager::class)->setPermissions($role, [DocType::named('quotation')->id => ['read']]);
        $reader = app(UserManager::class)->create(['name' => 'Reader', 'email' => 'reader@acme.test', 'password' => 'secret-secret-1']);
        $this->flushSession();
        $this->actingAs($reader)->get(self::LIST)->assertForbidden();
        app(UserManager::class)->setRoles($reader, [$role->id]);
        $this->flushSession();
        $this->actingAs($reader->refresh());
        $this->assertSame([null], array_values(array_unique(array_column($this->props()['list']['rows'], 'action'))), 'Reading offers no steps');
        $this->assertNull($this->props()['createUrl']);
    }

    private function make(): void
    {
        $offer = fn (array $values = []) => $this->create('quotation', $values + ['customer_id' => $this->customer, 'company_id' => $this->company->id, 'posting_date' => now()->toDateString(),
            'items' => [['item_id' => $this->service, 'qty' => '1', 'rate' => '1000']]]);
        $sent = fn (array $values = []) => $this->documents->submit($offer($values), $this->admin)->refresh();
        $this->offers = [
            'draft' => $offer(),
            'waiting' => $sent(['valid_for' => '30 days', 'items' => [['item_id' => $this->service, 'qty' => '3', 'rate' => '1000']]]),
            'soon' => $sent(['customer_id' => null, 'new_customer_name' => 'New shop A', 'new_customer_phone' => '07705551234', 'valid_till' => now()->addDays(3)->toDateString(), 'items' => [['item_id' => $this->service, 'qty' => '2', 'rate' => '1000']]]),
            'yes' => $sent(), 'no' => $sent(), 'invoiced' => $sent(), 'ordered' => $sent(),
            'expired' => $sent(['posting_date' => now()->subDays(20)->toDateString(), 'valid_for' => '15 days']),
            'cancelled' => $sent(),
        ];
        DB::table('quotations')->where('id', $this->offers['yes']->id)->update(['status' => 'Said Yes']);
        DB::table('quotations')->where('id', $this->offers['no']->id)->update(['status' => 'Said No', 'refused_reason' => 'Price too high']);
        $this->documents->cancel($this->offers['cancelled'], $this->admin);
        $all = fn ($r) => (string) $r->qty;
        $this->invoice = $this->documents->submit(app(SellingChain::class)->make($this->offers['invoiced'], 'sales_invoice', $this->admin, $all), $this->admin);
        $this->documents->submit(app(SellingChain::class)->make($this->offers['ordered'], 'sales_order', $this->admin, $all), $this->admin);
    }

    private function props(string $query = ''): array
    {
        $page = $this->get(self::LIST.$query)->assertOk();

        return ['list' => $page->inertiaProps('list'), 'filters' => $page->inertiaProps('filters'), 'createUrl' => $page->inertiaProps('createUrl')];
    }

    private function create(string $docType, array $values): Document
    {
        return $this->documents->create(DocType::named($docType), $values, $this->admin);
    }
}
