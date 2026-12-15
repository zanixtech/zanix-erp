<?php

namespace Tests\Feature\Inventory;

use App\Inventory\InventoryDocTypes as T;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Reports\Stock\BatchBalanceReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;

class BatchSerialTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $main;

    private int $shop;

    private int $y;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->y = now()->year;
        $this->main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');
        $this->shop = $this->documents->create(DocType::named('warehouse'), ['warehouse_name' => 'Duhok Shop', 'company_id' => $this->company->id,
            'parent_warehouse_id' => DB::table('warehouses')->where('warehouse_name', 'like', 'All Warehouses%')->value('id')], $this->admin)->id;
    }

    public function test_batches_are_tracked_per_warehouse_and_expired_ones_stay_put(): void
    {
        $milk = $this->item('MILK', 'Milk powder', ['has_batch_no' => true]);
        $fresh = $this->batch($milk, 'B-100', "{$this->y}-12-31");
        $old = $this->batch($milk, 'B-090', "{$this->y}-03-15");

        $this->entry(T::RECEIPT, '03-01', [['item_id' => $milk, 'batch_id' => $fresh, 'qty' => '20', 'basic_rate' => '5000', 't_warehouse_id' => $this->main],
            ['item_id' => $milk, 'batch_id' => $old, 'qty' => '5', 'basic_rate' => '5000', 't_warehouse_id' => $this->main]]);

        $this->assertRefused(fn () => $this->entry(T::ISSUE, '03-02', [['item_id' => $milk, 'qty' => '1', 's_warehouse_id' => $this->main]]), 'Row 1: Milk powder uses batch numbers; choose its batch.');
        $this->assertRefused(fn () => $this->entry(T::ISSUE, '03-02', [['item_id' => $milk, 'batch_id' => $fresh, 'qty' => '21', 's_warehouse_id' => $this->main]]),
            "Row 1: batch B-100 has only 20 in Main Store - AT on {$this->y}-03-02.");
        $this->assertRefused(fn () => $this->entry(T::TRANSFER, '03-20', [['item_id' => $milk, 'batch_id' => $old, 'qty' => '1', 's_warehouse_id' => $this->main, 't_warehouse_id' => $this->shop]]),
            "Row 1: batch B-090 expired on {$this->y}-03-15, so it can't be issued or transferred.");

        $this->entry(T::TRANSFER, '03-05', [['item_id' => $milk, 'batch_id' => $fresh, 'qty' => '8', 's_warehouse_id' => $this->main, 't_warehouse_id' => $this->shop]]);
        $this->assertSame(['12', '8'], [$this->batchQty($fresh, $this->main), $this->batchQty($fresh, $this->shop)]);
    }

    public function test_batch_balance_and_the_expiry_reminder(): void
    {
        $milk = $this->item('MILK', 'Milk powder', ['has_batch_no' => true]);
        $soon = $this->batch($milk, 'B-SOON', now()->addDays(10)->toDateString());
        $later = $this->batch($milk, 'B-LATER', now()->addDays(200)->toDateString());
        $this->entry(T::RECEIPT, '01-02', [['item_id' => $milk, 'batch_id' => $soon, 'qty' => '6', 'basic_rate' => '100', 't_warehouse_id' => $this->main],
            ['item_id' => $milk, 'batch_id' => $later, 'qty' => '9', 'basic_rate' => '100', 't_warehouse_id' => $this->main]]);

        $report = app(BatchBalanceReport::class)->run(['company_id' => $this->company->id, 'to_date' => now()->toDateString()], $this->admin);
        $this->assertSame([['B-SOON', '6 Piece', '10'], ['B-LATER', '9 Piece', '200']], array_map(fn ($r) => [$r['batch'], $r['qty'], $r['days']], $report->rows));

        $this->assertSame(['MILK · Milk powder, batch B-SOON: 6 in Main Store - AT expires on '.now()->addDays(10)->toDateString().'.'],
            array_column($this->homeWidgets()['expiring_batches']['data']['batches'], 'text'), 'B-LATER is not due yet');
    }

    public function test_an_earlier_issue_cannot_empty_a_batch_used_later(): void
    {
        $milk = $this->item('MILK', 'Milk powder', ['has_batch_no' => true]);
        $batch = $this->batch($milk, 'B-1', null);
        $other = $this->batch($milk, 'B-2', null); // enough milk overall, but not enough of B-1
        $this->entry(T::RECEIPT, '03-01', [['item_id' => $milk, 'batch_id' => $batch, 'qty' => '10', 'basic_rate' => '100', 't_warehouse_id' => $this->main],
            ['item_id' => $milk, 'batch_id' => $other, 'qty' => '10', 'basic_rate' => '100', 't_warehouse_id' => $this->main]]);
        $later = $this->entry(T::ISSUE, '03-10', [['item_id' => $milk, 'batch_id' => $batch, 'qty' => '8', 's_warehouse_id' => $this->main]]);

        $this->assertRefused(fn () => $this->entry(T::ISSUE, '03-05', [['item_id' => $milk, 'batch_id' => $batch, 'qty' => '5', 's_warehouse_id' => $this->main]]),
            "Batch B-1 would go below zero in Main Store - AT on {$this->y}-03-10 (after {$later->name})");
    }

    public function test_serial_numbers_are_created_on_receipt_and_followed_everywhere(): void
    {
        $phone = $this->item('PHONE', 'Phone', ['has_serial_no' => true]);

        $receipt = $this->entry(T::RECEIPT, '03-01', [['item_id' => $phone, 'qty' => '3', 'basic_rate' => '400000', 't_warehouse_id' => $this->main, 'serial_nos' => "SN-1\nSN-2, SN-3"]]);
        $this->assertSame(['SN-1' => $this->main, 'SN-2' => $this->main, 'SN-3' => $this->main], $this->serials());

        $this->entry(T::TRANSFER, '03-02', [['item_id' => $phone, 'qty' => '1', 's_warehouse_id' => $this->main, 't_warehouse_id' => $this->shop, 'serial_nos' => 'SN-2']]);
        $sold = $this->entry(T::ISSUE, '03-03', [['item_id' => $phone, 'qty' => '1', 's_warehouse_id' => $this->shop, 'serial_nos' => 'SN-2']]);
        $this->assertSame(['SN-1' => $this->main, 'SN-2' => null, 'SN-3' => $this->main], $this->serials());
        $this->assertSame('Delivered', DB::table('serial_nos')->where('serial_no', 'SN-2')->value('status'));

        $this->documents->cancel($sold->refresh(), $this->admin);
        $this->assertSame($this->shop, $this->serials()['SN-2'], 'Cancelling puts it back where it was');
        $this->assertSame('Active', DB::table('serial_nos')->where('serial_no', 'SN-2')->value('status'));
    }

    public function test_serial_numbers_are_checked(): void
    {
        $phone = $this->item('PHONE', 'Phone', ['has_serial_no' => true]);
        $this->entry(T::RECEIPT, '03-01', [['item_id' => $phone, 'qty' => '2', 'basic_rate' => '400000', 't_warehouse_id' => $this->main, 'serial_nos' => "SN-1\nSN-2"]]);

        $this->assertRefused(fn () => $this->entry(T::RECEIPT, '03-02', [['item_id' => $phone, 'qty' => '2', 'basic_rate' => '1', 't_warehouse_id' => $this->main, 'serial_nos' => 'SN-9']]),
            'Row 1: Phone uses serial numbers: enter 2, one per line (there are 1).');
        $this->assertRefused(fn () => $this->entry(T::RECEIPT, '03-02', [['item_id' => $phone, 'qty' => '1', 'basic_rate' => '1', 't_warehouse_id' => $this->shop, 'serial_nos' => 'SN-1']]),
            'Row 1: SN-1 is already in stock (Main Store - AT).');
        $this->assertRefused(fn () => $this->entry(T::ISSUE, '03-02', [['item_id' => $phone, 'qty' => '1', 's_warehouse_id' => $this->shop, 'serial_nos' => 'SN-1']]),
            "Row 1: SN-1 isn't in Duhok Shop on {$this->y}-03-02.");
        $this->assertRefused(fn () => $this->entry(T::ISSUE, '02-20', [['item_id' => $phone, 'qty' => '1', 's_warehouse_id' => $this->main, 'serial_nos' => 'SN-1']]),
            "Row 1: SN-1 has movements after {$this->y}-02-20; enter this one later or cancel those first.");
        $this->assertRefused(fn () => $this->entry(T::ISSUE, '03-02', [['item_id' => $phone, 'qty' => '2', 's_warehouse_id' => $this->main, 'serial_nos' => "SN-1\nSN-1"]]),
            'Row 1: a serial number is listed twice.');
    }

    public function test_stock_counts_send_batch_and_serial_items_to_receipts_and_issues(): void
    {
        $phone = $this->item('PHONE', 'Phone', ['has_serial_no' => true]);

        $this->assertRefused(fn () => $this->documents->create(DocType::named('stock_reconciliation'), ['posting_date' => "{$this->y}-03-01", 'warehouse_id' => $this->main,
            'items' => [['item_id' => $phone, 'qty' => '1', 'valuation_rate' => '1']]], $this->admin), 'Row 1: Phone uses batch or serial numbers.');
    }

    private function item(string $code, string $name, array $extra = []): int
    {
        return $this->documents->create(DocType::named('item'), $extra + ['name' => $code, 'item_name' => $name,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
    }

    private function batch(int $item, string $number, ?string $expiry): int
    {
        return $this->documents->create(DocType::named('batch'), ['item_id' => $item, 'batch_no' => $number, 'expiry_date' => $expiry], $this->admin)->id;
    }

    private function entry(string $type, string $monthDay, array $rows): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('stock_entry'), [
            'stock_entry_type' => $type, 'posting_date' => "{$this->y}-{$monthDay}", 'items' => $rows,
        ], $this->admin), $this->admin);
    }

    private function batchQty(int $batch, int $warehouse): string
    {
        $qty = bcadd((string) DB::table('stock_ledger_entries')->where(['batch_id' => $batch, 'warehouse_id' => $warehouse, 'is_cancelled' => false])->sum('actual_qty'), '0', 6);

        return rtrim(rtrim($qty, '0'), '.');
    }

    public function test_the_sales_invoice_items_table_has_a_batch_column(): void
    {
        $items = fn (string $doctype) => collect($this->withoutVite()->get("http://acme.zanix.test/next/d/{$doctype}/new")->inertiaProps('layout'))
            ->flatMap(fn (array $tab) => collect($tab['sections'])->flatMap(fn (array $section) => collect($section['columns'])->flatten(1)))->firstWhere('name', 'items');

        $batch = collect($items('sales_invoice')['columns'])->firstWhere('name', 'batch_id');
        $this->assertSame('batch', $batch['link'] ?? null, 'A column on sales invoices');
        $this->assertNotContains('batch_id', array_column($items('purchase_invoice')['columns'], 'name'), 'Purchase invoices keep it inside the row');
        $this->assertContains('batch_id', array_column($items('purchase_invoice')['rowFields'], 'name'));
    }

    /** @return array<string, ?int> serial => warehouse */
    private function serials(): array
    {
        return DB::table('serial_nos')->orderBy('serial_no')->pluck('warehouse_id', 'serial_no')->map(fn ($w) => $w === null ? null : (int) $w)->all();
    }

    private function assertRefused(callable $call, string $contains): void
    {
        try {
            $call();
            $this->fail('Expected a refusal: '.$contains);
        } catch (ValidationException $e) {
            $this->assertStringContainsString($contains, collect($e->errors())->flatten()->implode(' | '));
        }
    }

    /** @return array<string, array<string, mixed>> the React home page's widgets, by key */
    private function homeWidgets(): array
    {
        $this->withoutVite();
        $widgets = [];
        $this->get('http://acme.zanix.test/next')->assertOk()->assertInertia(function (Assert $page) use (&$widgets) {
            $widgets = array_column($page->toArray()['props']['widgets'], null, 'key');
        });

        return $widgets;
    }
}
