<?php

namespace Tests\Feature\Inventory;

use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Models\GlEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class LandedCostTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $fan;

    private int $lamp;

    private int $main;

    private int $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $group = DB::table('item_groups')->where('item_group_name', 'Products')->value('id');
        $piece = DB::table('uoms')->where('uom_name', 'Piece')->value('id');
        $this->fan = $this->documents->create(DocType::named('item'), ['name' => 'FAN', 'item_name' => 'Fan', 'item_group_id' => $group, 'stock_uom_id' => $piece], $this->admin)->id;
        $this->lamp = $this->documents->create(DocType::named('item'), ['name' => 'LAMP', 'item_name' => 'Lamp', 'item_group_id' => $group, 'stock_uom_id' => $piece], $this->admin)->id;
        $this->main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');
        $this->supplier = $this->documents->create(DocType::named('supplier'), ['name' => 'S-CN', 'supplier_name' => 'China Import',
            'supplier_group_id' => DB::table('supplier_groups')->where('supplier_group_name', 'Foreign')->value('id')], $this->admin)->id;
    }

    public function test_shipping_and_customs_raise_the_cost_and_re_cost_what_was_already_sold(): void
    {
        $receipt = $this->documents->submit($this->documents->create(DocType::named('purchase_receipt'), [
            'supplier_id' => $this->supplier, 'posting_date' => now()->subDays(5)->toDateString(), 'set_warehouse_id' => $this->main,
            'items' => [['item_id' => $this->fan, 'qty' => '10', 'rate' => '30000'], ['item_id' => $this->lamp, 'qty' => '20', 'rate' => '5000']],
        ], $this->admin), $this->admin);
        $this->issue($this->fan, '4', now()->subDays(2)->toDateString()); // 4 fans used before the charges arrived

        $voucher = $this->documents->create(DocType::named('landed_cost_voucher'), ['posting_date' => now()->toDateString(), 'distribute_by' => 'Amount',
            'receipts' => [['receipt_type' => 'purchase_receipt', 'receipt_name' => $receipt->name]],
            'charges' => [['account_id' => $this->account('5500'), 'description' => 'Shipping', 'amount' => '30000'], ['account_id' => $this->account('2140'), 'description' => 'Customs', 'amount' => '10000']]], $this->admin);

        $items = $this->documents->rows($voucher, 'items');
        $this->assertSame(['30000.000', '10000.000'], $items->map(fn ($r) => (string) $r->applicable_charges)->all(), '300,000 of fans and 100,000 of lamps share 40,000');
        $this->documents->submit($voucher, $this->admin);

        // Fans now cost 33,000 each; 6 are left, 4 were issued.
        $this->assertSame('198000.000', (string) DB::table('bins')->where(['item_id' => $this->fan, 'warehouse_id' => $this->main])->value('stock_value'));
        $this->assertSame('110000.000', (string) DB::table('bins')->where(['item_id' => $this->lamp, 'warehouse_id' => $this->main])->value('stock_value'));
        $issueCost = GlEntry::query()->where(['account_id' => $this->account('5950'), 'is_cancelled' => false])->where('voucher_type', 'stock_entry')->selectRaw('sum(debit) - sum(credit) as c')->value('c');
        $this->assertSame('132000.000', bcadd((string) $issueCost, '0', 3), 'The 4 issued fans are re-costed: 4 × 33,000');
        $gl = GlEntry::query()->where(['voucher_type' => 'landed_cost_voucher', 'voucher_id' => $voucher->id])->get();
        $this->assertSame('40000.000', bcadd((string) $gl->sum('debit'), '0', 3));
        $this->assertSame('30000.000', $gl->firstWhere('account_id', $this->account('5500'))->credit, 'Shipping cleared into stock');
        $this->assertInSync();

        $this->documents->cancel($voucher->refresh(), $this->admin);
        $this->assertSame('180000.000', (string) DB::table('bins')->where(['item_id' => $this->fan])->value('stock_value'));
        $this->assertInSync();
    }

    public function test_a_receipt_cannot_be_cancelled_under_its_landed_cost(): void
    {
        $receipt = $this->documents->submit($this->documents->create(DocType::named('purchase_receipt'), [
            'supplier_id' => $this->supplier, 'posting_date' => now()->toDateString(), 'set_warehouse_id' => $this->main,
            'items' => [['item_id' => $this->fan, 'qty' => '10', 'rate' => '30000']],
        ], $this->admin), $this->admin);
        $voucher = $this->documents->submit($this->documents->create(DocType::named('landed_cost_voucher'), ['posting_date' => now()->toDateString(), 'distribute_by' => 'Amount',
            'receipts' => [['receipt_type' => 'purchase_receipt', 'receipt_name' => $receipt->name]], 'charges' => [['account_id' => $this->account('5500'), 'amount' => '20000']]], $this->admin), $this->admin);

        try {
            $this->documents->cancel($receipt->refresh(), $this->admin);
            $this->fail('Cancelled under its landed cost: 20,000 would stay in stock with nothing to carry it');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($voucher->name, $e->errors()['docstatus'][0]);
        }

        $this->documents->cancel($voucher->refresh(), $this->admin);
        $this->documents->cancel($receipt->refresh(), $this->admin);
        $this->assertSame('0.000', (string) DB::table('bins')->where(['item_id' => $this->fan])->value('stock_value'));
        $this->assertInSync();
    }

    public function test_by_quantity_and_receipts_are_checked(): void
    {
        $receipt = $this->documents->submit($this->documents->create(DocType::named('purchase_receipt'), [
            'supplier_id' => $this->supplier, 'posting_date' => now()->toDateString(), 'set_warehouse_id' => $this->main,
            'items' => [['item_id' => $this->fan, 'qty' => '1', 'rate' => '30000'], ['item_id' => $this->lamp, 'qty' => '3', 'rate' => '5000']],
        ], $this->admin), $this->admin);

        $voucher = $this->documents->create(DocType::named('landed_cost_voucher'), ['posting_date' => now()->toDateString(), 'distribute_by' => 'Quantity',
            'receipts' => [['receipt_type' => 'purchase_receipt', 'receipt_name' => $receipt->name]], 'charges' => [['account_id' => $this->account('5500'), 'amount' => '1000']]], $this->admin);
        $this->assertSame(['250.000', '750.000'], $this->documents->rows($voucher, 'items')->map(fn ($r) => (string) $r->applicable_charges)->all());

        try {
            $this->documents->create(DocType::named('landed_cost_voucher'), ['posting_date' => now()->toDateString(),
                'receipts' => [['receipt_type' => 'purchase_receipt', 'receipt_name' => 'NOPE']], 'charges' => [['account_id' => $this->account('5500'), 'amount' => '0']]], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame('Row 1: NOPE isn\'t a submitted receipt of this company that added stock.', $e->errors()['receipts.0.receipt_name'][0]);
            $this->assertSame('Row 1: the amount must be more than 0.', $e->errors()['charges.0.amount'][0]);
        }
    }

    private function issue(int $item, string $qty, string $date): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('stock_entry'), ['stock_entry_type' => 'Material Issue', 'posting_date' => $date,
            'items' => [['item_id' => $item, 'qty' => $qty, 's_warehouse_id' => $this->main]]], $this->admin), $this->admin);
    }

    private function account(string $number): int
    {
        return Account::query()->where(['company_id' => $this->company->id, 'account_number' => $number])->value('id');
    }

    private function assertInSync(): void
    {
        $gl = GlEntry::query()->where(['account_id' => $this->account('1140'), 'is_cancelled' => false])->selectRaw('coalesce(sum(debit),0) - coalesce(sum(credit),0) as b')->value('b');
        $this->assertSame(bcadd((string) DB::table('bins')->sum('stock_value'), '0', 3), bcadd((string) $gl, '0', 3), 'Stock account equals stock value');
    }
}
