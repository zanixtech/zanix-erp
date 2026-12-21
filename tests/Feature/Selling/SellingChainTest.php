<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\GlEntry;
use App\Selling\SellingChain;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class SellingChainTest extends MetadataTestCase
{
    private DocumentService $documents;

    private SellingChain $chain;

    private int $customer;

    private int $fan;

    private int $install;

    private int $main;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->chain = app(SellingChain::class);
        $this->customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        $group = DB::table('item_groups')->where('item_group_name', 'Products')->value('id');
        $piece = DB::table('uoms')->where('uom_name', 'Piece')->value('id');
        $this->fan = $this->documents->create(DocType::named('item'), ['name' => 'FAN', 'item_name' => 'Ceiling fan', 'item_group_id' => $group, 'stock_uom_id' => $piece], $this->admin)->id;
        $this->install = $this->documents->create(DocType::named('item'), ['name' => 'INSTALL', 'item_name' => 'Installation', 'item_group_id' => $group, 'stock_uom_id' => $piece, 'is_stock_item' => false], $this->admin)->id;
        $this->main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');

        $receipt = $this->documents->create(DocType::named('stock_entry'), ['stock_entry_type' => 'Material Receipt', 'posting_date' => now()->toDateString(),
            'items' => [['item_id' => $this->fan, 'qty' => '20', 'basic_rate' => '40000', 't_warehouse_id' => $this->main]]], $this->admin);
        $this->documents->submit($receipt, $this->admin);
        $this->company->forceFill(['uses_delivery_notes' => true])->save();
    }

    public function test_order_delivery_invoice_posts_stock_and_sale_exactly_once(): void
    {
        $order = $this->submit('sales_order', [['item_id' => $this->fan, 'qty' => '10', 'rate' => '60000'], ['item_id' => $this->install, 'qty' => '10', 'rate' => '5000']]);
        $this->assertSame('To Deliver and Bill', $order->refresh()->status);
        $this->assertStringStartsWith('SAL-ORD-', $order->name);

        // Half delivered.
        $delivery = $this->chain->make($order, 'delivery_note', $this->admin, fn ($r) => SellingChain::left($r, 'delivered_qty'));
        $rows = $this->documents->rows($delivery, 'items');
        $delivery = $this->documents->update($delivery, ['items' => $rows->map(fn ($r) => ['id' => $r->id, 'item_id' => $r->item_id, 'uom_id' => $r->uom_id, 'qty' => '5', 'rate' => (string) $r->rate, 'warehouse_id' => $this->main])->all()], $this->admin);
        $this->documents->submit($delivery, $this->admin);

        $this->assertSame(['50.000', '0.000', 'To Deliver and Bill'], [$this->pct($order->refresh()->per_delivered), $this->pct($order->per_billed), $order->status], 'Half delivered, not yet invoiced');
        $this->assertSame('15.000000', (string) DB::table('bins')->where('item_id', $this->fan)->value('actual_qty'), 'The delivery took the fans out of stock');
        $this->assertSame('200000.000', bcadd((string) GlEntry::query()->where(['voucher_type' => 'delivery_note', 'voucher_id' => $delivery->id])->sum('debit'), '0', 3), 'Cost of 5 fans');

        // Invoice the delivery: the sale is posted, stock doesn't move again.
        $invoice = $this->chain->make($delivery->refresh(), 'sales_invoice', $this->admin, fn ($r) => SellingChain::left($r, 'billed_qty'), ['update_stock' => false]);
        $this->documents->submit($invoice, $this->admin);

        $this->assertSame('325000.000', $invoice->refresh()->grand_total, '5 × 60,000 + 5 × 5,000');
        $this->assertSame('15.000000', (string) DB::table('bins')->where('item_id', $this->fan)->value('actual_qty'), 'Not taken out twice');
        $this->assertSame(0, DB::table('stock_ledger_entries')->where(['voucher_type' => 'sales_invoice', 'voucher_id' => $invoice->id])->count());
        $this->assertSame('Completed', $delivery->refresh()->status);
        $this->assertSame(['50.000', '50.000'], [$this->pct($order->refresh()->per_delivered), $this->pct($order->per_billed)]);

        // The rest: delivered and billed.
        $this->submitDraft($this->chain->make($order, 'delivery_note', $this->admin, fn ($r) => SellingChain::left($r, 'delivered_qty')));
        $this->assertSame('To Bill', $order->refresh()->status);
        $this->submitDraft($this->chain->make($order, 'sales_invoice', $this->admin, fn ($r) => SellingChain::left($r, 'billed_qty'), ['update_stock' => false]));
        $this->assertSame('Completed', $order->refresh()->status);
    }

    public function test_a_contractor_goes_from_quotation_straight_to_invoice(): void
    {
        $quotation = $this->submit('quotation', [['item_id' => $this->install, 'qty' => '3', 'rate' => '50000']]);
        $this->assertSame('Open', $quotation->refresh()->status);

        $invoice = $this->chain->make($quotation, 'sales_invoice', $this->admin, fn ($r) => (string) $r->qty);
        $this->documents->submit($invoice, $this->admin);

        $this->assertSame('Ordered', $quotation->refresh()->status);
        $this->assertSame('150000.000', $invoice->refresh()->grand_total);
    }

    public function test_more_than_ordered_is_refused_and_cancelling_rolls_back(): void
    {
        $order = $this->submit('sales_order', [['item_id' => $this->fan, 'qty' => '4', 'rate' => '60000']]);
        $delivery = $this->chain->make($order, 'delivery_note', $this->admin, fn ($r) => SellingChain::left($r, 'delivered_qty'));
        $row = $this->documents->rows($delivery, 'items')->first();
        $delivery = $this->documents->update($delivery, ['items' => [['id' => $row->id, 'item_id' => $this->fan, 'uom_id' => $row->uom_id, 'qty' => '6', 'rate' => '60000', 'warehouse_id' => $this->main]]], $this->admin);

        try {
            $this->documents->submit($delivery, $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('would be more than the 4 on the order', collect($e->errors())->flatten()->first());
        }

        $delivery = $this->documents->update($delivery->refresh(), ['items' => [['id' => $row->id, 'item_id' => $this->fan, 'uom_id' => $row->uom_id, 'qty' => '4', 'rate' => '60000', 'warehouse_id' => $this->main]]], $this->admin);
        $this->documents->submit($delivery, $this->admin);
        $this->assertSame('To Bill', $order->refresh()->status);

        try {
            $this->documents->cancel($order->refresh(), $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringStartsWith('This order was already delivered or billed', $e->errors()['docstatus'][0]);
        }

        $this->documents->cancel($delivery->refresh(), $this->admin);
        $this->assertSame(['0.000', 'To Deliver and Bill'], [$this->pct($order->refresh()->per_delivered), $order->status]);
        $this->assertSame('20.000000', (string) DB::table('bins')->where('item_id', $this->fan)->value('actual_qty'));
    }

    public function test_a_delivered_line_cannot_move_stock_again_or_be_forged(): void
    {
        $order = $this->submit('sales_order', [['item_id' => $this->fan, 'qty' => '2', 'rate' => '60000']]);
        $delivery = $this->submitDraft($this->chain->make($order, 'delivery_note', $this->admin, fn ($r) => SellingChain::left($r, 'delivered_qty')));
        $line = DB::table('delivery_note_items')->where('parent_id', $delivery->id)->value('id');

        try {
            $this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $this->customer, 'update_stock' => true, 'set_warehouse_id' => $this->main,
                'items' => [['item_id' => $this->fan, 'qty' => '2', 'rate' => '60000', 'dn_detail_id' => $line]]], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame('Row 1: these goods already left stock with their delivery note. Untick "Update Stock".', $e->errors()['items.0.item_id'][0]);
        }

        $other = $this->documents->create(DocType::named('customer'), ['name' => 'C-OTHER', 'phone' => self::uniquePhone(), 'customer_name' => 'Other',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        try {
            $this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $other, 'update_stock' => false,
                'items' => [['item_id' => $this->fan, 'qty' => '2', 'rate' => '60000', 'dn_detail_id' => $line]]], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('isn\'t a submitted one of this customer', $e->errors()['items.0.item_id'][0]);
        }
    }

    public function test_an_invoice_that_moves_stock_counts_as_delivered(): void
    {
        $this->company->forceFill(['uses_delivery_notes' => false])->save();
        $order = $this->submit('sales_order', [['item_id' => $this->fan, 'qty' => '3', 'rate' => '60000']]);

        $this->submitDraft($this->chain->make($order, 'sales_invoice', $this->admin, fn ($r) => SellingChain::left($r, 'billed_qty'), ['update_stock' => true]));

        $this->assertSame(['100.000', '100.000', 'Completed'], [$this->pct($order->refresh()->per_delivered), $this->pct($order->per_billed), $order->status]);
        $this->expectException(ValidationException::class);
        $this->chain->make($order, 'delivery_note', $this->admin, fn ($r) => SellingChain::left($r, 'delivered_qty')); // nothing left to deliver
    }

    public function test_the_buttons_make_the_next_document(): void
    {
        $order = $this->submit('sales_order', [['item_id' => $this->fan, 'qty' => '2', 'rate' => '60000']]);

        $this->withoutVite();
        $url = 'http://acme.zanix.test/next/d/sales_order/'.$order->id;
        $actions = array_column($this->get($url)->inertiaProps('actions'), 'name');
        $this->assertContains('makeDeliveryNote', $actions);
        $this->assertContains('makeInvoice', $actions);

        $response = $this->post($url.'/actions/makeDeliveryNote');
        $response->assertRedirect('/next/d/delivery_note/'.DB::table('delivery_notes')->sole()->id); // opens the new draft
    }

    private function submit(string $type, array $items): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named($type), [
            'customer_id' => $this->customer, 'posting_date' => now()->toDateString(), 'set_warehouse_id' => $this->main, 'items' => $items,
        ], $this->admin), $this->admin);
    }

    private function pct(mixed $value): string
    {
        return bcadd((string) $value, '0', 3);
    }

    private function submitDraft(Document $draft): Document
    {
        return $this->documents->submit($draft, $this->admin);
    }
}
