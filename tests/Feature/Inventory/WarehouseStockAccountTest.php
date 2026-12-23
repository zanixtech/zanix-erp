<?php

namespace Tests\Feature\Inventory;

use App\Inventory\InventoryDocTypes as T;
use App\Inventory\StockAccounts;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Models\GlEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

/** A warehouse with its own stock account (one per shop, as in NLD's ERPNext): its stock value posts there. */
class WarehouseStockAccountTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $item;

    private int $main;

    private int $shop;

    private int $shopStock;

    private int $y;

    protected function setUp(): void
    {
        parent::setUp();
        // Stock is dated in March: keep "now" in the middle of the company's one fiscal year.
        $this->travelTo(now()->setDate(now()->year, 6, 15)->startOfDay());

        $this->documents = app(DocumentService::class);
        $this->y = now()->year;
        $this->item = $this->documents->create(DocType::named('item'), [
            'name' => 'FAN', 'item_name' => 'Ceiling fan', 'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'),
            'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id'),
        ], $this->admin)->id;
        $this->main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');
        $this->shopStock = $this->documents->create(DocType::named('account'), ['account_name' => 'Ranya Shop Stock', 'account_number' => '1141',
            'parent_account_id' => Account::query()->whereKey($this->account('1140'))->value('parent_account_id'), 'root_type' => 'Asset', 'account_type' => 'Stock',
            'company_id' => $this->company->id], $this->admin)->id;
        $this->shop = $this->documents->create(DocType::named('warehouse'), ['warehouse_name' => 'Ranya Shop', 'company_id' => $this->company->id,
            'parent_warehouse_id' => $this->allWarehouses(), 'account_id' => $this->shopStock], $this->admin)->id;
    }

    public function test_stock_received_into_the_shop_posts_to_its_own_stock_account(): void
    {
        $receipt = $this->entry(T::RECEIPT, '03-01', [['qty' => '10', 'basic_rate' => '1000', 't_warehouse_id' => $this->shop]]);

        $gl = GlEntry::query()->where(['voucher_type' => 'stock_entry', 'voucher_id' => $receipt->id])->get();
        $this->assertSame('10000.000', (string) $gl->firstWhere('account_id', $this->shopStock)->debit);
        $this->assertNull($gl->firstWhere('account_id', $this->account('1140')), 'Nothing on the company\'s stock account');
        $this->assertInSync();
    }

    public function test_a_transfer_between_stock_accounts_moves_the_value_and_an_issue_credits_the_shop(): void
    {
        $this->entry(T::RECEIPT, '03-01', [['qty' => '10', 'basic_rate' => '1000', 't_warehouse_id' => $this->main]]);
        $transfer = $this->entry(T::TRANSFER, '03-03', [['qty' => '4', 's_warehouse_id' => $this->main, 't_warehouse_id' => $this->shop]]);

        $gl = GlEntry::query()->where(['voucher_type' => 'stock_entry', 'voucher_id' => $transfer->id])->get();
        $this->assertSame(['4000.000', '4000.000'], [(string) $gl->firstWhere('account_id', $this->shopStock)->debit, (string) $gl->firstWhere('account_id', $this->account('1140'))->credit]);
        $this->assertInSync();

        $issue = $this->entry(T::ISSUE, '03-05', [['qty' => '1', 's_warehouse_id' => $this->shop]]);
        $this->assertSame('1000.000', (string) GlEntry::query()->where(['voucher_type' => 'stock_entry', 'voucher_id' => $issue->id, 'account_id' => $this->shopStock])->value('credit'));
        $this->assertInSync();

        // Cancelling the transfer is refused while the shop still needs that stock; the issue first.
        $this->documents->cancel($issue->refresh(), $this->admin);
        $this->documents->cancel($transfer->refresh(), $this->admin);
        $this->assertInSync();
    }

    public function test_an_earlier_dated_change_corrects_the_value_between_the_two_accounts(): void
    {
        $this->entry(T::RECEIPT, '03-01', [['qty' => '10', 'basic_rate' => '1000', 't_warehouse_id' => $this->main]]);
        $transfer = $this->entry(T::TRANSFER, '03-10', [['qty' => '5', 's_warehouse_id' => $this->main, 't_warehouse_id' => $this->shop]]);

        $this->entry(T::RECEIPT, '02-20', [['qty' => '10', 'basic_rate' => '500', 't_warehouse_id' => $this->main]]); // FIFO: the transfer now takes the older, cheaper stock

        $shop = GlEntry::query()->where(['voucher_type' => 'stock_entry', 'voucher_id' => $transfer->id, 'account_id' => $this->shopStock, 'is_cancelled' => false])->get();
        $this->assertSame('2500.000', bcsub($shop->sum('debit'), $shop->sum('credit'), 3), 'The shop now holds 5 × 500');
        $this->assertInSync();
    }

    public function test_a_sale_from_the_shop_credits_its_stock_account(): void
    {
        $this->entry(T::RECEIPT, '03-01', [['qty' => '10', 'basic_rate' => '1000', 't_warehouse_id' => $this->shop]]);
        $customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-RANYA', 'phone' => self::uniquePhone(), 'customer_name' => 'Ranya Customer',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;

        $invoice = $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $customer, 'posting_date' => "{$this->y}-03-05",
            'update_stock' => true, 'set_warehouse_id' => $this->shop, 'items' => [['item_id' => $this->item, 'qty' => '3', 'rate' => '2000']]], $this->admin), $this->admin);

        $this->assertSame('3000.000', (string) GlEntry::query()->where(['voucher_type' => 'sales_invoice', 'voucher_id' => $invoice->id, 'account_id' => $this->shopStock])->value('credit'));
        $this->assertInSync();
    }

    public function test_a_warehouse_without_its_own_account_uses_its_groups_then_the_companys(): void
    {
        $group = $this->documents->create(DocType::named('warehouse'), ['warehouse_name' => 'Ranya Shops', 'company_id' => $this->company->id,
            'parent_warehouse_id' => $this->allWarehouses(), 'is_group' => true, 'account_id' => $this->shopStock], $this->admin)->id;
        $counter = $this->documents->create(DocType::named('warehouse'), ['warehouse_name' => 'Ranya Counter', 'company_id' => $this->company->id, 'parent_warehouse_id' => $group], $this->admin)->id;

        $this->assertSame($this->shopStock, StockAccounts::of($this->company, $counter));
        $this->assertSame($this->account('1140'), StockAccounts::of($this->company, $this->main));
    }

    public function test_the_account_must_be_a_stock_account_and_cannot_change_once_stock_moved(): void
    {
        $shop = Document::for(DocType::named('warehouse'))->findOrFail($this->shop);
        $this->assertRefused(fn () => $this->documents->update($shop, ['account_id' => $this->account('5950')], $this->admin), 'Choose a stock account of this company');

        // No stock yet: it can still change.
        $this->documents->update($shop, ['account_id' => null], $this->admin);
        $this->documents->update($shop->refresh(), ['account_id' => $this->shopStock], $this->admin);

        $this->entry(T::RECEIPT, '03-01', [['qty' => '1', 'basic_rate' => '1000', 't_warehouse_id' => $this->shop]]);
        $this->assertRefused(fn () => $this->documents->update($shop->refresh(), ['account_id' => null], $this->admin),
            'Stock has already moved in Ranya Shop, and its value is posted to Ranya Shop Stock');
        $this->assertSame($this->shopStock, (int) $shop->refresh()->account_id);

        // Giving a used group an account would move its warehouses' stock to it: refused too.
        $all = Document::for(DocType::named('warehouse'))->findOrFail($this->allWarehouses());
        $this->entry(T::RECEIPT, '03-02', [['qty' => '1', 'basic_rate' => '1000', 't_warehouse_id' => $this->main]]);
        $this->assertRefused(fn () => $this->documents->update($all, ['account_id' => $this->shopStock], $this->admin), 'Stock has already moved in Main Store');
    }

    private function entry(string $type, string $monthDay, array $rows): Document
    {
        $entry = $this->documents->create(DocType::named('stock_entry'), [
            'stock_entry_type' => $type, 'posting_date' => "{$this->y}-{$monthDay}",
            'items' => array_map(fn ($r) => $r + ['item_id' => $this->item], $rows),
        ], $this->admin);

        return $this->documents->submit($entry, $this->admin);
    }

    /** Each stock account equals the value of the stock in the warehouses that post to it. */
    private function assertInSync(): void
    {
        foreach ([$this->account('1140') => $this->main, $this->shopStock => $this->shop] as $account => $warehouse) {
            $gl = GlEntry::query()->where(['account_id' => $account, 'is_cancelled' => false])->selectRaw('coalesce(sum(debit),0) - coalesce(sum(credit),0) as b')->value('b');
            $this->assertSame(bcadd((string) DB::table('bins')->where('warehouse_id', $warehouse)->sum('stock_value'), '0', 3), bcadd((string) $gl, '0', 3), "Account {$account}");
        }
    }

    private function allWarehouses(): int
    {
        return (int) DB::table('warehouses')->where('warehouse_name', 'like', 'All Warehouses%')->value('id');
    }

    private function account(string $number): int
    {
        return Account::query()->where(['company_id' => $this->company->id, 'account_number' => $number])->value('id');
    }

    private function assertRefused(callable $call, string $contains): void
    {
        try {
            $call();
            $this->fail('Expected a refusal');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($contains, collect($e->errors())->flatten()->first());
        }
    }
}
