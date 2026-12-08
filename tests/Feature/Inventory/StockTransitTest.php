<?php

namespace Tests\Feature\Inventory;

use App\Inventory\Controllers\StockEntryController;
use App\Inventory\InventoryDocTypes as T;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Reports\Stock\GoodsInTransitReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class StockTransitTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $item;

    private int $main;

    private int $shop;

    private int $transit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->item = $this->documents->create(DocType::named('item'), ['name' => 'BOX', 'item_name' => 'Tile box',
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Box')->value('id')], $this->admin)->id;
        $this->main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');
        $this->transit = (int) DB::table('warehouses')->where('is_transit', true)->value('id');
        $this->shop = $this->documents->create(DocType::named('warehouse'), ['warehouse_name' => 'Sulaymaniyah Shop', 'company_id' => $this->company->id,
            'parent_warehouse_id' => DB::table('warehouses')->where('warehouse_name', 'like', 'All Warehouses%')->value('id')], $this->admin)->id;

        $this->submit(T::RECEIPT, [['qty' => '100', 'basic_rate' => '20000', 't_warehouse_id' => $this->main]]);
    }

    public function test_goods_sent_through_transit_wait_there_until_received(): void
    {
        $sent = $this->send('50');

        $this->assertSame('In Transit', $sent->refresh()->transit_status);
        $this->assertSame(['50', '50', '0'], [$this->qty($this->main), $this->qty($this->transit), $this->qty($this->shop)], 'Not in the shop yet, and not counted twice');
        $row = $this->documents->rows($sent, 'items')->first();
        $this->assertSame([$this->transit, $this->shop], [(int) $row->t_warehouse_id, (int) $row->final_warehouse_id]);

        $receipt = app(StockEntryController::class)->makeReceipt($sent, $this->admin);
        $this->assertSame($sent->id, (int) $receipt->outgoing_stock_entry_id);
        $this->assertSame(0, bccomp('50', (string) $this->documents->rows($receipt, 'items')->first()->qty, 6));
        $this->documents->submit($receipt, $this->admin);

        $this->assertSame(['50', '0', '50'], [$this->qty($this->main), $this->qty($this->transit), $this->qty($this->shop)]);
        $this->assertSame('Received', $sent->refresh()->transit_status);
        $this->assertSame('1000000.000', (string) DB::table('bins')->where(['item_id' => $this->item, 'warehouse_id' => $this->shop])->value('stock_value'), 'The goods keep their cost on the way');
    }

    public function test_goods_can_arrive_in_parts_but_not_more_than_was_sent(): void
    {
        $sent = $this->send('50');
        $receipt = app(StockEntryController::class)->makeReceipt($sent, $this->admin);

        $row = $this->documents->rows($receipt, 'items')->first();
        $receipt = $this->documents->update($receipt, ['items' => [['id' => $row->id, 'item_id' => $this->item, 'qty' => '30', 's_warehouse_id' => $this->transit, 't_warehouse_id' => $this->shop]]], $this->admin);
        $this->documents->submit($receipt, $this->admin);
        $this->assertSame('Partly Received', $sent->refresh()->transit_status);

        $rest = app(StockEntryController::class)->makeReceipt($sent->refresh(), $this->admin);
        $this->assertSame(0, bccomp('20', (string) $this->documents->rows($rest, 'items')->first()->qty, 6), 'The next receipt offers what is left');

        $row = $this->documents->rows($rest, 'items')->first();
        try {
            $this->documents->update($rest, ['items' => [['id' => $row->id, 'item_id' => $this->item, 'qty' => '25', 's_warehouse_id' => $this->transit, 't_warehouse_id' => $this->shop]]], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame('Row 1: only 20 Box of this item are still on the road.', $e->errors()['items.0.qty'][0]);
        }

        $report = app(GoodsInTransitReport::class)->run(['company_id' => $this->company->id], $this->admin);
        $this->assertSame(['50', '30', '20 Box', 'Sulaymaniyah Shop'], [$report->rows[0]['sent'], $report->rows[0]['received'], $report->rows[0]['on_road'], $report->rows[0]['to']]);
    }

    public function test_a_transfer_cannot_be_cancelled_after_its_goods_arrived(): void
    {
        $sent = $this->send('10');
        $receipt = $this->documents->submit(app(StockEntryController::class)->makeReceipt($sent, $this->admin), $this->admin);

        try {
            $this->documents->cancel($sent->refresh(), $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame("Goods from this transfer were already received ({$receipt->name}). Cancel those receipts first.", $e->errors()['docstatus'][0]);
        }

        $this->documents->cancel($receipt->refresh(), $this->admin);
        $this->assertSame('In Transit', $sent->refresh()->transit_status, 'Cancelling the receipt puts the goods back on the road');
        $this->documents->cancel($sent->refresh(), $this->admin);
        $this->assertSame(['100', '0', '0'], [$this->qty($this->main), $this->qty($this->transit), $this->qty($this->shop)]);
    }

    public function test_a_receipt_only_holds_goods_from_its_transfer(): void
    {
        $sent = $this->send('10');
        $receipt = app(StockEntryController::class)->makeReceipt($sent, $this->admin);
        $row = $this->documents->rows($receipt, 'items')->first();

        try {
            $this->documents->update($receipt, ['items' => [
                ['id' => $row->id, 'item_id' => $this->item, 'qty' => '10', 's_warehouse_id' => $this->transit, 't_warehouse_id' => $this->shop],
                ['item_id' => $this->item, 'qty' => '5', 's_warehouse_id' => $this->main, 't_warehouse_id' => $this->shop],
            ]], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame("Row 2: this receipt can only hold goods sent with {$sent->name}. Use the Receive button on that transfer.", $e->errors()['items.1.item_id'][0]);
        }
    }

    public function test_the_receive_button_opens_the_draft_receipt(): void
    {
        $sent = $this->send('10');

        $this->withoutVite();
        $url = 'http://acme.zanix.test/next/d/stock_entry/'.$sent->id;
        $this->assertContains('receive', array_column($this->get($url)->inertiaProps('actions'), 'name'));

        $response = $this->post($url.'/actions/receive');

        $receipt = DB::table('stock_entries')->where('outgoing_stock_entry_id', $sent->id)->sole();
        $response->assertRedirect('/next/d/stock_entry/'.$receipt->id);
    }

    private function send(string $qty): Document
    {
        return $this->submit(T::TRANSFER, [['qty' => $qty, 's_warehouse_id' => $this->main, 't_warehouse_id' => $this->shop]], ['add_to_transit' => true]);
    }

    private function submit(string $type, array $rows, array $extra = []): Document
    {
        $entry = $this->documents->create(DocType::named('stock_entry'), $extra + [
            'stock_entry_type' => $type, 'posting_date' => now()->toDateString(),
            'items' => array_map(fn ($r) => $r + ['item_id' => $this->item], $rows),
        ], $this->admin);

        return $this->documents->submit($entry, $this->admin);
    }

    private function qty(int $warehouse): string
    {
        $qty = (string) (DB::table('bins')->where(['item_id' => $this->item, 'warehouse_id' => $warehouse])->value('actual_qty') ?? '0');

        return str_contains($qty, '.') ? rtrim(rtrim($qty, '0'), '.') : $qty;
    }
}
