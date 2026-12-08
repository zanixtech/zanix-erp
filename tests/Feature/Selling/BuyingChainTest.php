<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Models\GlEntry;
use App\Selling\SellingChain;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class BuyingChainTest extends MetadataTestCase
{
    private DocumentService $documents;

    private SellingChain $chain;

    private int $supplier;

    private int $fan;

    private int $main;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->chain = app(SellingChain::class);
        $this->supplier = $this->documents->create(DocType::named('supplier'), ['name' => 'S-ALI', 'supplier_name' => 'Ali Trading',
            'supplier_group_id' => DB::table('supplier_groups')->where('supplier_group_name', 'Local')->value('id')], $this->admin)->id;
        $this->fan = $this->documents->create(DocType::named('item'), ['name' => 'FAN', 'item_name' => 'Ceiling fan',
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
        $this->main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');
        $this->company->forceFill(['uses_purchase_receipts' => true])->save();
    }

    public function test_request_order_receipt_invoice_posts_stock_and_debt_once(): void
    {
        $request = $this->documents->submit($this->documents->create(DocType::named('purchase_request'), ['posting_date' => now()->toDateString(), 'set_warehouse_id' => $this->main,
            'items' => [['item_id' => $this->fan, 'qty' => '10']]], $this->admin), $this->admin);
        $this->assertSame('Pending', $request->refresh()->status);

        $order = $this->chain->make($request, 'purchase_order', $this->admin, fn ($r) => SellingChain::left($r, 'ordered_qty'), ['supplier_id' => $this->supplier]);
        $row = $this->documents->rows($order, 'items')->first();
        $order = $this->documents->update($order, ['items' => [['id' => $row->id, 'item_id' => $this->fan, 'uom_id' => $row->uom_id, 'qty' => '10', 'rate' => '40000', 'warehouse_id' => $this->main]]], $this->admin);
        $this->documents->submit($order, $this->admin);
        $this->assertSame(['Ordered', 'To Receive and Bill'], [$request->refresh()->status, $order->refresh()->status]);

        $receipt = $this->documents->submit($this->chain->make($order, 'purchase_receipt', $this->admin, fn ($r) => SellingChain::left($r, 'received_qty')), $this->admin);
        $this->assertSame('10.000000', (string) DB::table('bins')->where('item_id', $this->fan)->value('actual_qty'));
        $gl = $this->gl($receipt);
        $this->assertSame(['400000.000', '400000.000'], [$gl['1140']['debit'], $gl['2170']['credit']], 'In stock, waiting for the invoice');
        $this->assertSame('To Bill', $order->refresh()->status);

        // The invoice comes at a slightly higher price: the difference goes to stock adjustment.
        $invoice = $this->chain->make($receipt->refresh(), 'purchase_invoice', $this->admin, fn ($r) => SellingChain::left($r, 'billed_qty'), ['update_stock' => false]);
        $line = $this->documents->rows($invoice, 'items')->first();
        $invoice = $this->documents->update($invoice, ['items' => [['id' => $line->id, 'item_id' => $this->fan, 'uom_id' => $line->uom_id, 'qty' => '10', 'rate' => '40500']]], $this->admin);
        $this->documents->submit($invoice, $this->admin);

        $gl = $this->gl($invoice);
        $this->assertSame('400000.000', $gl['2170']['debit'], 'Clears what the receipt booked');
        $this->assertSame('5000.000', $gl['5950']['debit'], 'Price difference');
        $this->assertSame('405000.000', $gl['2110']['credit'], 'Owed to the supplier');
        $this->assertSame('10.000000', (string) DB::table('bins')->where('item_id', $this->fan)->value('actual_qty'), 'Stock not added twice');
        $this->assertSame(['Completed', 'Completed'], [$order->refresh()->status, $receipt->refresh()->status]);
        $this->assertSame('0.000', $this->balance('2170'), 'Nothing left waiting');
    }

    public function test_an_invoice_that_adds_stock_counts_as_received(): void
    {
        $this->company->forceFill(['uses_purchase_receipts' => false])->save();
        $order = $this->order('4');

        $this->documents->submit($this->chain->make($order, 'purchase_invoice', $this->admin, fn ($r) => SellingChain::left($r, 'billed_qty'), ['update_stock' => true]), $this->admin);

        $this->assertSame('Completed', $order->refresh()->status);
        $this->assertSame('4.000000', (string) DB::table('bins')->where('item_id', $this->fan)->value('actual_qty'));
    }

    public function test_more_than_ordered_is_refused_and_receipts_with_invoices_stay(): void
    {
        $order = $this->order('3');
        $receipt = $this->chain->make($order, 'purchase_receipt', $this->admin, fn ($r) => SellingChain::left($r, 'received_qty'));
        $row = $this->documents->rows($receipt, 'items')->first();
        $receipt = $this->documents->update($receipt, ['items' => [['id' => $row->id, 'item_id' => $this->fan, 'uom_id' => $row->uom_id, 'qty' => '5', 'rate' => '40000', 'warehouse_id' => $this->main]]], $this->admin);

        try {
            $this->documents->submit($receipt, $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('would be more than the 3 on the order', collect($e->errors())->flatten()->first());
        }

        $receipt = $this->documents->update($receipt->refresh(), ['items' => [['id' => $row->id, 'item_id' => $this->fan, 'uom_id' => $row->uom_id, 'qty' => '3', 'rate' => '40000', 'warehouse_id' => $this->main]]], $this->admin);
        $this->documents->submit($receipt, $this->admin);
        $invoice = $this->documents->submit($this->chain->make($receipt->refresh(), 'purchase_invoice', $this->admin, fn ($r) => SellingChain::left($r, 'billed_qty'), ['update_stock' => false]), $this->admin);

        try {
            $this->documents->cancel($receipt->refresh(), $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame("This receipt was already invoiced ({$invoice->name}). Cancel the invoices first.", $e->errors()['docstatus'][0]);
        }
    }

    public function test_the_request_button_asks_for_the_supplier(): void
    {
        $request = $this->documents->submit($this->documents->create(DocType::named('purchase_request'), ['posting_date' => now()->toDateString(),
            'items' => [['item_id' => $this->fan, 'qty' => '2', 'warehouse_id' => $this->main]]], $this->admin), $this->admin);

        $this->withoutVite();
        $url = 'http://acme.zanix.test/next/d/purchase_request/'.$request->id.'/actions/makePurchaseOrder';
        $this->post($url, ['data' => []])->assertSessionHasErrors('data.supplier_id');
        $this->assertSame(0, DB::table('purchase_orders')->count());

        $response = $this->post($url, ['data' => ['supplier_id' => $this->supplier]]);

        $order = DB::table('purchase_orders')->sole();
        $response->assertRedirect('/next/d/purchase_order/'.$order->id);
        $this->assertSame($this->supplier, (int) $order->supplier_id);
    }

    private function order(string $qty): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('purchase_order'), ['supplier_id' => $this->supplier, 'posting_date' => now()->toDateString(),
            'set_warehouse_id' => $this->main, 'items' => [['item_id' => $this->fan, 'qty' => $qty, 'rate' => '40000']]], $this->admin), $this->admin);
    }

    private function balance(string $number): string
    {
        $id = Account::query()->where(['company_id' => $this->company->id, 'account_number' => $number])->value('id');

        return bcadd((string) GlEntry::query()->where(['account_id' => $id, 'is_cancelled' => false])->selectRaw('coalesce(sum(debit),0) - coalesce(sum(credit),0) as b')->value('b'), '0', 3);
    }

    /** @return array<string, array{debit: string, credit: string}> */
    private function gl(Document $voucher): array
    {
        return GlEntry::query()->join('accounts', 'accounts.id', '=', 'gl_entries.account_id')
            ->where(['voucher_type' => $voucher->docType()->name, 'voucher_id' => $voucher->id, 'is_cancelled' => false])
            ->groupBy('accounts.account_number')->selectRaw('accounts.account_number, sum(debit) as debit, sum(credit) as credit')->get()
            ->mapWithKeys(fn ($r) => [$r->account_number => ['debit' => bcadd((string) $r->debit, '0', 3), 'credit' => bcadd((string) $r->credit, '0', 3)]])->all();
    }
}
