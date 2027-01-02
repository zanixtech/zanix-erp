<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentActions;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metadata\MetadataTestCase;

/** The sales order list in its own design (Aga, 2027-01-02). */
class SalesOrderListTest extends MetadataTestCase
{
    private const LIST = 'http://acme.zanix.test/next/d/sales_order';

    private DocumentService $documents;

    private int $customer;

    private int $oil;

    private int $service;

    private int $warehouse;

    /** @var array<string, Document> */
    private array $orders = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->documents = app(DocumentService::class);
        $this->customer = $this->create('customer', ['name' => 'C-K', 'customer_name' => 'Karwan Market', 'phone' => '07501234567',
            'customer_group_id' => DB::table('customer_groups')->where('is_group', false)->value('id')])->id;
        $item = ['item_group_id' => DB::table('item_groups')->where('is_group', false)->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')];
        $this->oil = $this->create('item', $item + ['name' => 'OIL', 'item_name' => 'Oil', 'is_stock_item' => true])->id;
        $this->service = $this->create('item', $item + ['name' => 'SRV', 'item_name' => 'Fitting', 'is_stock_item' => false])->id;
        $this->warehouse = (int) DB::table('warehouses')->where(['company_id' => $this->company->id, 'is_group' => false])->value('id');
        DB::table('companies')->where('id', $this->company->id)->update(['uses_delivery_notes' => true]);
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
        $this->assertSame(['all' => 8, 'drafts' => 1, 'to_deliver' => 3, 'late' => 1, 'to_invoice' => 1, 'done' => 1, 'closed' => 1], $props['list']['tabs']);
        // Whole: 4,000 of goods and 1,000 of work; part: 3 of 4 pieces left, at 900 each after its discount; late: 4,000.
        $this->assertSame([['code' => 'IQD', 'amount' => '10,700']], $props['list']['sum'], 'The goods still to leave, as they are charged');
        foreach (['drafts' => 'draft', 'late' => 'late', 'to_invoice' => 'delivered', 'done' => 'done', 'closed' => 'closed'] as $tab => $name) {
            $this->assertSame([$this->orders[$name]->id], array_column($this->props('?tab='.$tab)['list']['rows'], 'id'), $tab);
        }

        $rows = collect($props['list']['rows'])->keyBy('id');
        $of = fn (string $name, string ...$keys) => array_map(fn ($key) => $rows[$this->orders[$name]->id][$key], $keys);
        $step = fn (string $name) => $rows[$this->orders[$name]->id]['action']['name'] ?? null;
        $this->assertSame(['to_deliver', 3, 0, 0, 'IQD 5,000'], $of('whole', 'status', 'daysLeft', 'delivered', 'invoiced', 'total'));
        $this->assertSame(['part', null, 25, 0], $of('part', 'status', 'daysLeft', 'delivered', 'invoiced'));
        $this->assertSame(['to_deliver', -5], $of('late', 'status', 'daysLeft'));
        $this->assertSame(['to_invoice', 100, 0], $of('delivered', 'status', 'delivered', 'invoiced'));
        $this->assertSame(['done', null, 100, 100], $of('done', 'status', 'daysLeft', 'delivered', 'invoiced'));
        $this->assertSame(['continue', 'deliver', 'deliver', 'deliver', 'invoice', null, null, null], array_map($step, ['draft', 'whole', 'part', 'late', 'delivered', 'done', 'closed', 'cancelled']));

        DB::table('companies')->where('id', $this->company->id)->update(['uses_delivery_notes' => false]);
        $this->assertSame('invoice', collect($this->props()['list']['rows'])->firstWhere('id', $this->orders['whole']->id)['action']['name'], 'The invoice delivers');
        $this->assertCount(8, $this->props('?q=karwan')['list']['rows']);
        $this->assertSame([$this->orders['late']->id], array_slice(array_column($this->props('?sort=delivery_date&dir=asc')['list']['rows'], 'id'), 0, 1));
    }

    public function test_the_export_and_who_may_see_it(): void
    {
        $this->make();
        $lines = array_map(fn ($line) => str_getcsv($line), explode("\n", trim(substr($this->get(self::LIST.'/export?tab=late')->assertOk()->streamedContent(), 3))));
        $this->assertSame(['Order', 'Date', 'Customer', 'Deliver by', 'Currency', 'Total', 'Delivered (%)', 'Invoiced (%)', 'Status'], $lines[0]);
        $this->assertSame(['Karwan Market', '4000.000', '0', 'To deliver'], [$lines[1][2], $lines[1][5], $lines[1][6], $lines[1][8]]);
        $this->post(self::LIST.'/columns', ['columns' => ['status', 'closed_reason']])->assertRedirect();
        $this->assertSame([['status'], ['closed_reason']], [$this->props()['list']['own'], array_column($this->props()['list']['columns'], 'key')]);

        $role = app(RoleManager::class)->create('Reader');
        app(RoleManager::class)->setPermissions($role, [DocType::named('sales_order')->id => ['read']]);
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
        $this->documents->submit($this->create('stock_entry', ['stock_entry_type' => 'Material Receipt', 'posting_date' => now()->subDays(20)->toDateString(),
            'items' => [['item_id' => $this->oil, 'qty' => '100', 't_warehouse_id' => $this->warehouse, 'basic_rate' => '600']]]), $this->admin);
        $order = fn (array $values = []) => $this->create('sales_order', $values + ['customer_id' => $this->customer, 'company_id' => $this->company->id, 'posting_date' => now()->toDateString(), 'deliver_in' => 'In 7 days',
            'set_warehouse_id' => $this->warehouse, 'items' => [['item_id' => $this->oil, 'qty' => '4', 'rate' => '1000']]]);
        $sent = fn (array $values = []) => $this->documents->submit($order($values), $this->admin)->refresh();
        $this->orders = [
            'draft' => $order(),
            'whole' => $sent(['deliver_in' => 'In 3 days', 'items' => [['item_id' => $this->oil, 'qty' => '4', 'rate' => '1000'], ['item_id' => $this->service, 'qty' => '1', 'rate' => '1000']]]),
            'part' => $sent(['discount_amount' => '400']), 'delivered' => $sent(), 'done' => $sent(), 'closed' => $sent(), 'cancelled' => $sent(),
            'late' => $sent(['posting_date' => now()->subDays(8)->toDateString(), 'deliver_in' => 'In 3 days']),
        ];
        foreach (['part' => '1', 'delivered' => '4', 'done' => '4'] as $name => $qty) {
            $note = $this->act($name, 'makeDeliveryNote');
            $this->documents->submit($this->documents->update($note, ['items' => [['id' => $this->documents->rows($note, 'items')->first()->id, 'qty' => $qty]]], $this->admin), $this->admin);
        }
        $this->documents->submit($this->act('done', 'invoiceDelivered'), $this->admin);
        $this->act('closed', 'closeOrder', ['reason' => 'They do not want the rest']);
        $this->documents->cancel($this->orders['cancelled'], $this->admin);
    }

    private function act(string $order, string $name, array $answers = []): Document
    {
        $actions = app(DocumentActions::class);
        $order = $this->orders[$order]->refresh();

        return $actions->run($actions->find($order->docType(), $order, $this->admin, $name), $order, $this->admin, $answers)[0];
    }

    private function props(string $query = ''): array
    {
        $page = $this->get(self::LIST.$query)->assertOk();

        return ['list' => $page->inertiaProps('list'), 'createUrl' => $page->inertiaProps('createUrl')];
    }

    private function create(string $docType, array $values): Document
    {
        return $this->documents->create(DocType::named($docType), $values, $this->admin);
    }
}
