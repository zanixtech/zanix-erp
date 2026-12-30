<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Selling\Controllers\SalesInvoiceController;
use App\Selling\SellingChain;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

/** A product bundle through the whole sale: order, delivery, invoice, return, and the till offline. */
class BundlesTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $customer;

    private int $shirt;

    private int $socks;

    private int $set;

    private int $main;

    protected function setUp(): void
    {
        parent::setUp();
        $this->documents = app(DocumentService::class);
        $this->customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        $this->main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');
        $this->shirt = $this->item('SHIRT', 'Shirt');
        $this->socks = $this->item('SOCKS', 'Socks');
        $this->set = $this->item('SET', 'Shirt with socks', ['is_stock_item' => false]);
        $this->submit('stock_entry', ['stock_entry_type' => 'Material Receipt', 'posting_date' => now()->subDay()->toDateString(), 'items' => [
            ['item_id' => $this->shirt, 'qty' => '10', 'basic_rate' => '8000', 't_warehouse_id' => $this->main], ['item_id' => $this->socks, 'qty' => '20', 'basic_rate' => '1000', 't_warehouse_id' => $this->main]]]);
        // One shirt and two pairs of socks.
        $this->documents->create(DocType::named('product_bundle'), ['item_id' => $this->set, 'items' => [['item_id' => $this->shirt, 'qty' => '1'], ['item_id' => $this->socks, 'qty' => '2']]], $this->admin);
    }

    public function test_an_order_with_a_bundle_waits_for_its_delivery(): void
    {
        $this->company->forceFill(['uses_delivery_notes' => true])->save();
        $order = $this->submit('sales_order', ['customer_id' => $this->customer, 'posting_date' => now()->toDateString(), 'items' => [['item_id' => $this->set, 'qty' => '3', 'rate' => '15000', 'warehouse_id' => $this->main]]]);
        $this->assertSame('To Deliver and Bill', $order->refresh()->status, 'Not delivered already because a bundle keeps no stock');

        $note = app(SellingChain::class)->make($order, 'delivery_note', $this->admin, fn ($r) => SellingChain::left($r, 'delivered_qty'));
        $this->documents->submit($note, $this->admin);
        $this->assertSame('To Bill', $order->refresh()->status);
        $this->assertStock('7', '14');
    }

    public function test_a_bundle_item_on_a_purchase_order_isnt_waited_for(): void
    {
        $supplier = $this->documents->create(DocType::named('supplier'), ['name' => 'S-ALI', 'supplier_name' => 'Ali Trading',
            'supplier_group_id' => DB::table('supplier_groups')->where('supplier_group_name', 'Local')->value('id')], $this->admin)->id;
        $order = $this->submit('purchase_order', ['supplier_id' => $supplier, 'posting_date' => now()->toDateString(), 'items' => [['item_id' => $this->set, 'qty' => '1', 'rate' => '9000']]]);
        $this->assertSame('To Bill', $order->refresh()->status, 'It keeps no stock, so nothing is received');
    }

    public function test_an_item_listed_twice_in_an_imported_bundle_leaves_both_times(): void
    {
        $row = (array) DB::table('product_bundle_items')->where('item_id', $this->shirt)->first();
        DB::table('product_bundle_items')->insert(array_diff_key(['idx' => 3] + $row, ['id' => true]));
        $this->submit('sales_invoice', $this->invoice('1'));
        $this->assertStock('8', '18');
    }

    public function test_an_invoice_cant_leave_a_bundles_items_in_stock(): void
    {
        try {
            $this->documents->create(DocType::named('sales_invoice'), $this->invoice('1') + ['update_stock' => false], $this->admin);
            $this->fail('The set was sold and nothing left stock.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Tick "Update Stock"', $e->errors()['items.0.item_id'][0]);
        }
    }

    public function test_a_returned_bundle_brings_its_items_back(): void
    {
        $invoice = $this->submit('sales_invoice', $this->invoice('2'));
        $this->assertStock('8', '16');

        // With its invoice.
        $return = app(SalesInvoiceController::class)->makeReturn($invoice, $this->admin);
        $row = $this->documents->rows($return, 'items')->first();
        $this->documents->submit($this->documents->update($return, ['items' => [['id' => $row->id, 'item_id' => $this->set, 'qty' => '1']]], $this->admin), $this->admin);
        $this->assertStock('9', '18');

        // Without a receipt (a manager approves it).
        $this->admin->forceFill(['approval_pin' => Hash::make('4321')])->save();
        $this->submit('sales_return', ['customer_id' => $this->customer, 'posting_date' => now()->toDateString(), 'without_receipt' => true, 'approval_pin' => '4321', 'update_stock' => true, 'set_warehouse_id' => $this->main,
            'items' => [['item_id' => $this->set, 'qty' => '1', 'rate' => '15000', 'warehouse_id' => $this->main]]]);
        $this->assertStock('10', '20');
        $this->assertSame('100000.000', (string) DB::table('bins')->sum('stock_value'), 'At what they cost');
    }

    public function test_items_with_batches_or_serials_arent_offered_in_a_bundle(): void
    {
        $phone = $this->item('PHONE', 'Phone', ['has_serial_no' => true]);
        $deal = $this->item('DEAL', 'Phone deal', ['is_stock_item' => false]);
        $this->expectExceptionMessage('uses batch or serial numbers');
        $this->documents->create(DocType::named('product_bundle'), ['item_id' => $deal, 'items' => [['item_id' => $phone, 'qty' => '1']]], $this->admin);
    }

    public function test_a_service_in_a_bundle_takes_nothing_out_of_stock(): void
    {
        $wrap = $this->item('WRAP', 'Gift wrapping', ['is_stock_item' => false]);
        $gift = $this->bundle('Gift', [[$this->shirt, '1'], [$wrap, '1']]);
        $invoice = $this->submit('sales_invoice', ['items' => [['item_id' => $gift, 'qty' => '2', 'rate' => '15000', 'warehouse_id' => $this->main]]] + $this->invoice('1'));
        $this->assertStock('8', '20');
        $this->assertSame([$this->shirt], DB::table('stock_ledger_entries')->where(['voucher_type' => 'sales_invoice', 'voucher_id' => $invoice->id])->pluck('item_id')->map(fn ($id) => (int) $id)->all());

        $return = app(SalesInvoiceController::class)->makeReturn($invoice, $this->admin);
        $this->documents->submit($return, $this->admin);
        $this->assertStock('10', '20');
    }

    public function test_a_bundle_of_only_services_is_sold_like_a_service(): void
    {
        $plan = $this->bundle('Hotel system with app', [[$this->item('HOTEL', 'Hotel system', ['is_stock_item' => false]), '1'], [$this->item('APP', 'Mobile app', ['is_stock_item' => false]), '1']]);
        // No warehouse and no Update Stock needed, and nothing to deliver.
        $invoice = $this->submit('sales_invoice', ['update_stock' => false, 'items' => [['item_id' => $plan, 'qty' => '1', 'rate' => '500000']]] + $this->invoice('1'));
        $this->assertSame('500000.000', (string) $invoice->grand_total);
        $this->submit('sales_invoice', ['items' => [['item_id' => $plan, 'qty' => '1', 'rate' => '500000']]] + $this->invoice('1'));
        $this->assertSame(0, DB::table('stock_ledger_entries')->where('voucher_type', 'sales_invoice')->count());

        $this->company->forceFill(['uses_delivery_notes' => true])->save();
        $order = $this->submit('sales_order', ['customer_id' => $this->customer, 'posting_date' => now()->toDateString(), 'items' => [['item_id' => $plan, 'qty' => '1', 'rate' => '500000']]]);
        $this->assertSame('To Bill', $order->refresh()->status);
    }

    public function test_an_offline_sale_of_a_bundle_short_of_stock_is_flagged(): void
    {
        $cash = (int) DB::table('payment_methods')->where('method_name', 'Cash')->value('id');
        $profile = $this->documents->create(DocType::named('pos_profile'), ['profile_name' => 'Till', 'company_id' => $this->company->id, 'warehouse_id' => $this->main, 'customer_id' => $this->customer, 'cash_method_id' => $cash], $this->admin);
        $shift = $this->documents->create(DocType::named('pos_shift'), ['pos_profile_id' => $profile->id, 'counts' => [['payment_method_id' => $cash, 'opening_amount' => '0']]], $this->admin);
        $sale = fn (string $qty, string $total) => $this->postJson("http://acme.zanix.test/pos-api/shifts/{$shift->id}/offline", ['client_id' => (string) Str::uuid(), 'sold_at' => now()->toIso8601String(), 'cash' => $total,
            'lines' => [['item_id' => $this->set, 'qty' => $qty, 'rate' => '15000']]])->assertOk()->json();

        $fine = $sale('9', '135000');
        $this->assertSame('done', $fine['status'], json_encode($fine));
        $this->assertNull(DB::table('sales_invoices')->where('name', $fine['name'])->value('pos_review'));
        $short = $sale('2', '30000');
        $review = DB::table('sales_invoices')->where('name', $short['name'])->value('pos_review');
        $this->assertStringContainsString('Shirt: sold offline after the stock was gone; stock went below zero by 1.', (string) $review);
        $this->assertStringContainsString('Socks: sold offline after the stock was gone; stock went below zero by 2.', (string) $review);
    }

    /** @param  list<array{int, string}>  $items */
    private function bundle(string $name, array $items): int
    {
        return (int) $this->documents->create(DocType::named('product_bundle'), ['bundle_name' => $name, 'items' => array_map(fn ($r) => ['item_id' => $r[0], 'qty' => $r[1]], $items)], $this->admin)->item_id;
    }

    private function invoice(string $qty): array
    {
        return ['customer_id' => $this->customer, 'posting_date' => now()->toDateString(), 'set_warehouse_id' => $this->main, 'items' => [['item_id' => $this->set, 'qty' => $qty, 'rate' => '15000']]];
    }

    private function item(string $code, string $name, array $extra = []): int
    {
        return $this->documents->create(DocType::named('item'), $extra + ['name' => $code, 'item_name' => $name,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
    }

    private function submit(string $type, array $data): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named($type), $data, $this->admin), $this->admin);
    }

    private function assertStock(string $shirts, string $socks): void
    {
        $qty = fn (int $item) => bcadd((string) DB::table('bins')->where(['item_id' => $item, 'warehouse_id' => $this->main])->value('actual_qty'), '0', 0);
        $this->assertSame([$shirts, $socks], [$qty($this->shirt), $qty($this->socks)]);
    }
}
