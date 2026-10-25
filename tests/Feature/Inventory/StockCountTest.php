<?php

namespace Tests\Feature\Inventory;

use App\Inventory\Controllers\StockReconciliationController;
use App\Inventory\InventoryDocTypes as T;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Models\GlEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class StockCountTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $item;

    private int $main;

    private int $y;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->y = now()->year;
        $this->item = $this->item('LAMP', 'Desk lamp');
        $this->main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');
    }

    public function test_opening_stock_is_entered_with_its_cost_against_the_opening_account(): void
    {
        $count = $this->stockCount('01-01', [['qty' => '40', 'valuation_rate' => '12500']], ['purpose' => 'Opening Stock']);

        $this->assertBin('40', '500000.000');
        $this->assertSame('500000.000', $count->refresh()->difference_amount);
        $this->assertSame('500000.000', GlEntry::query()->where(['voucher_type' => 'stock_reconciliation', 'voucher_id' => $count->id, 'account_id' => $this->account('3900')])->value('credit'));
        $this->assertStringStartsWith('MAT-RECO-', $count->name);
    }

    public function test_a_count_sets_the_quantity_and_posts_the_shortage(): void
    {
        $this->receive('02-01', '40', '12500');

        $count = $this->stockCount('03-01', [['qty' => '37']]);

        $this->assertBin('37', '462500.000');
        $row = $this->documents->rows($count->refresh(), 'items')->first();
        $this->assertSame(['40', '-37500.000'], [rtrim(rtrim((string) $row->current_qty, '0'), '.'), (string) $row->amount_difference]);
        $this->assertSame('37500.000', GlEntry::query()->where(['voucher_type' => 'stock_reconciliation', 'voucher_id' => $count->id, 'account_id' => $this->account('5950')])->value('debit'), 'Three lamps missing cost 37,500');
    }

    public function test_a_count_stays_true_when_an_earlier_entry_is_added_later(): void
    {
        $this->receive('02-01', '40', '12500');
        $count = $this->stockCount('03-01', [['qty' => '37']]);

        $this->receive('02-15', '5', '12500'); // found later: a receipt before the count

        $this->assertBin('37', '462500.000', 'Still the 37 that were counted');
        $diff = GlEntry::query()->where(['voucher_type' => 'stock_reconciliation', 'voucher_id' => $count->id, 'account_id' => $this->account('5950'), 'is_cancelled' => false]);
        $this->assertSame('100000.000', bcsub((string) $diff->sum('debit'), (string) $diff->sum('credit'), 3), 'The shortage is now 8 lamps (100,000), corrected under the count');
    }

    public function test_surpluses_go_to_the_surplus_account_when_the_company_has_one(): void
    {
        $surplus = Account::query()->create(['company_id' => $this->company->id, 'account_number' => '2190', 'account_name' => 'Stock surplus',
            'parent_account_id' => Account::query()->where(['company_id' => $this->company->id, 'account_number' => '2100'])->value('id'), 'root_type' => 'Liability']);
        $this->company->forceFill(['stock_surplus_account_id' => $surplus->id])->save();
        $this->receive('02-01', '40', '12500');

        $count = $this->stockCount('03-01', [['qty' => '42']]);

        $this->assertSame('25000.000', GlEntry::query()->where(['voucher_type' => 'stock_reconciliation', 'voucher_id' => $count->id, 'account_id' => $surplus->id])->value('credit'), 'Two lamps found: credit the surplus account');
        $this->assertSame(0, GlEntry::query()->where(['voucher_type' => 'stock_reconciliation', 'voucher_id' => $count->id, 'account_id' => $this->account('5950')])->count());
    }

    public function test_a_new_rate_revalues_the_stock(): void
    {
        $this->receive('02-01', '10', '1000');

        $this->stockCount('03-01', [['qty' => '10', 'valuation_rate' => '1200']]);

        $this->assertBin('10', '12000.000');
    }

    public function test_items_with_no_cost_need_a_rate_and_rows_are_checked(): void
    {
        try {
            $this->stockCount('03-01', [['qty' => '5']]);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('has no cost in Main Store', collect($e->errors())->flatten()->first());
        }

        try {
            $this->documents->create(DocType::named('stock_reconciliation'), ['posting_date' => "{$this->y}-03-01", 'warehouse_id' => $this->main, 'items' => [
                ['item_id' => $this->item, 'qty' => '1', 'valuation_rate' => '1'], ['item_id' => $this->item, 'qty' => '-2'],
            ]], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('is already in row 1. Count it on one row.', $e->errors()['items.1.item_id'][0]);
            $this->assertSame('Row 2: the counted quantity must be 0 or more.', $e->errors()['items.1.qty'][0]);
        }
    }

    public function test_fetch_items_lists_what_the_warehouse_holds(): void
    {
        $other = $this->item('BULB', 'Light bulb');
        $this->receive('02-01', '40', '12500');
        $this->receive('02-01', '100', '1500', $other);

        $draft = $this->documents->create(DocType::named('stock_reconciliation'), ['posting_date' => "{$this->y}-03-01", 'warehouse_id' => $this->main, 'items' => [
            ['item_id' => $this->item, 'qty' => '39'],
        ]], $this->admin);
        $draft = app(StockReconciliationController::class)->fetchItems($draft, $this->admin);

        $rows = $this->documents->rows($draft, 'items');
        $this->assertCount(2, $rows, 'The lamp already on the count is not added twice');
        $this->assertSame(0, bccomp('100', (string) $rows->firstWhere('item_id', $other)->qty, 6), 'Counted starts as the quantity in the books');
    }

    public function test_cancelling_a_count_restores_the_books(): void
    {
        $this->receive('02-01', '40', '12500');
        $count = $this->stockCount('03-01', [['qty' => '37']]);

        $this->documents->cancel($count->refresh(), $this->admin);

        $this->assertBin('40', '500000.000');
    }

    private function stockCount(string $monthDay, array $rows, array $extra = []): Document
    {
        $count = $this->documents->create(DocType::named('stock_reconciliation'), $extra + [
            'posting_date' => "{$this->y}-{$monthDay}", 'warehouse_id' => $this->main,
            'items' => array_map(fn ($r) => $r + ['item_id' => $this->item], $rows),
        ], $this->admin);

        return $this->documents->submit($count, $this->admin);
    }

    private function receive(string $monthDay, string $qty, string $rate, ?int $item = null): void
    {
        $entry = $this->documents->create(DocType::named('stock_entry'), ['stock_entry_type' => T::RECEIPT, 'posting_date' => "{$this->y}-{$monthDay}",
            'items' => [['item_id' => $item ?? $this->item, 'qty' => $qty, 'basic_rate' => $rate, 't_warehouse_id' => $this->main]]], $this->admin);
        $this->documents->submit($entry, $this->admin);
    }

    private function item(string $code, string $name): int
    {
        return $this->documents->create(DocType::named('item'), ['name' => $code, 'item_name' => $name,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
    }

    private function assertBin(string $qty, string $value, string $message = ''): void
    {
        $bin = DB::table('bins')->where(['item_id' => $this->item, 'warehouse_id' => $this->main])->first();
        $this->assertSame([bcadd($qty, '0', 6), $value], [(string) $bin->actual_qty, (string) $bin->stock_value], $message);
        $gl = GlEntry::query()->where(['account_id' => $this->account('1140'), 'is_cancelled' => false])->selectRaw('coalesce(sum(debit),0) - coalesce(sum(credit),0) as b')->value('b');
        $this->assertSame(bcadd((string) DB::table('bins')->sum('stock_value'), '0', 3), bcadd((string) $gl, '0', 3), 'Stock account equals stock value');
    }

    private function account(string $number): int
    {
        return Account::query()->where(['company_id' => $this->company->id, 'account_number' => $number])->value('id');
    }
}
