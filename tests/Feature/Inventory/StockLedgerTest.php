<?php

namespace Tests\Feature\Inventory;

use App\Inventory\InventoryDocTypes as T;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Models\GlEntry;
use App\Reports\ReportExporter;
use App\Reports\Stock\StockBalanceReport;
use App\Reports\Stock\StockLedgerReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class StockLedgerTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $item;

    private int $main;

    private int $shop;

    private int $y;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->y = now()->year;
        $this->item = $this->documents->create(DocType::named('item'), [
            'name' => 'FAN', 'item_name' => 'Ceiling fan', 'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'),
            'stock_uom_id' => $this->uom('Piece'), 'uoms' => [['uom_id' => $this->uom('Carton'), 'conversion_factor' => '24']],
        ], $this->admin)->id;
        $this->main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');
        $this->shop = $this->documents->create(DocType::named('warehouse'), ['warehouse_name' => 'Erbil Shop', 'company_id' => $this->company->id,
            'parent_warehouse_id' => DB::table('warehouses')->where('warehouse_name', 'like', 'All Warehouses%')->value('id')], $this->admin)->id;
    }

    public function test_a_receipt_adds_stock_and_debits_the_stock_account(): void
    {
        $receipt = $this->receive('03-01', '10', '1000');

        $this->assertBin($this->main, '10', '10000.000');
        $this->assertSame('10000.000', $receipt->refresh()->total_value);
        $gl = GlEntry::query()->where(['voucher_type' => 'stock_entry', 'voucher_id' => $receipt->id])->get();
        $this->assertSame(['10000.000', '0.000'], [$gl->firstWhere('account_id', $this->account('1140'))->debit, $gl->firstWhere('account_id', $this->account('5950'))->debit]);
        $this->assertStringStartsWith('MAT-STE-', $receipt->name);
        $this->assertInSync();
    }

    public function test_fifo_issues_the_oldest_stock_first(): void
    {
        $this->receive('03-01', '10', '1000');
        $this->receive('03-02', '10', '1200');

        $issue = $this->issue('03-03', '15');

        $this->assertSame('16000.000', $issue->refresh()->total_value, '10 × 1,000 + 5 × 1,200');
        $this->assertBin($this->main, '5', '6000.000');
        $this->assertSame('16000.000', GlEntry::query()->where(['voucher_id' => $issue->id, 'voucher_type' => 'stock_entry', 'account_id' => $this->account('5950')])->value('debit'));
        $this->assertInSync();
    }

    public function test_moving_average_issues_at_the_average_cost(): void
    {
        $this->company->forceFill(['stock_valuation_method' => 'Moving Average'])->save();
        $this->receive('03-01', '10', '1000');
        $this->receive('03-02', '10', '1200');

        $this->assertSame('16500.000', $this->issue('03-03', '15')->refresh()->total_value, '15 × 1,100');
        $this->assertBin($this->main, '5', '5500.000');
        $this->assertInSync();
    }

    public function test_no_value_is_left_when_the_stock_runs_out(): void
    {
        $this->company->forceFill(['stock_valuation_method' => 'Moving Average'])->save();
        $this->receive('03-01', '3', '333.333'); // 999.999, average 333.333

        $this->issue('03-02', '1');
        $this->issue('03-03', '2');

        $this->assertBin($this->main, '0', '0.000');
        $this->assertInSync();
    }

    public function test_stock_cannot_go_below_zero_unless_the_company_allows_it(): void
    {
        $this->receive('03-01', '3', '1000');

        $this->assertRefused(fn () => $this->issue('03-02', '5'), "This would take FAN · Ceiling fan in Main Store - AT to -2 Piece on {$this->y}-03-02 (after ");

        $this->company->forceFill(['allow_negative_stock' => true])->save();
        $this->issue('03-02', '5');
        $this->assertBin($this->main, '-2', '-2000.000');
        $this->receive('03-03', '2', '1500');
        $this->assertBin($this->main, '0', '0.000');
    }

    public function test_an_item_with_no_cost_yet_cannot_be_issued(): void
    {
        $this->company->forceFill(['allow_negative_stock' => true])->save();

        $this->assertRefused(fn () => $this->issue('03-02', '1'), "FAN · Ceiling fan has no stock or cost in Main Store - AT on {$this->y}-03-02, so it can't be taken out.");
    }

    public function test_an_earlier_dated_receipt_recalculates_later_issues_and_corrects_their_posting(): void
    {
        $this->company->forceFill(['stock_valuation_method' => 'Moving Average'])->save();
        $this->receive('03-01', '10', '1000');
        $issue = $this->issue('03-10', '5');
        $this->assertSame('5000.000', $issue->refresh()->total_value);

        $this->receive('03-05', '10', '2000'); // average becomes 1,500 before the issue

        $sle = DB::table('stock_ledger_entries')->where(['voucher_type' => 'stock_entry', 'voucher_id' => $issue->id])->first();
        $this->assertSame('-7500.000', (string) $sle->stock_value_difference);
        $issueGl = GlEntry::query()->where(['voucher_type' => 'stock_entry', 'voucher_id' => $issue->id, 'account_id' => $this->account('5950')])->get();
        $this->assertSame('7500.000', bcsub($issueGl->sum('debit'), $issueGl->sum('credit'), 3), 'The issue now costs 7,500 in the ledger too');
        $this->assertStringContainsString('recalculated', $issueGl->last()->remarks);
        $this->assertBin($this->main, '15', '22500.000');
        $this->assertInSync();

        // Cancelling the issue reverses its correction along with it.
        $this->documents->cancel($issue->refresh(), $this->admin);
        $this->assertSame('0.000', bcsub(GlEntry::query()->where(['voucher_type' => 'stock_entry', 'voucher_id' => $issue->id, 'is_cancelled' => false])->sum('debit'), '0', 3));
        $this->assertBin($this->main, '20', '30000.000');
        $this->assertInSync();
    }

    public function test_an_earlier_dated_issue_that_would_empty_later_stock_is_refused(): void
    {
        $this->receive('03-01', '10', '1000');
        $later = $this->issue('03-10', '8');

        $this->assertRefused(fn () => $this->issue('03-05', '5'), "to -3 Piece on {$this->y}-03-10 (after {$later->name})");
        $this->assertBin($this->main, '2', '2000.000');
    }

    public function test_a_transfer_moves_stock_and_its_value_between_warehouses(): void
    {
        $this->receive('03-01', '10', '1000');
        $this->receive('03-02', '10', '1200');

        $transfer = $this->entry(T::TRANSFER, '03-03', [['qty' => '12', 's_warehouse_id' => $this->main, 't_warehouse_id' => $this->shop]]);

        $this->assertSame('12400.000', $transfer->refresh()->total_value, '10 × 1,000 + 2 × 1,200');
        $this->assertBin($this->main, '8', '9600.000');
        $this->assertBin($this->shop, '12', '12400.000');
        $this->assertSame(0, GlEntry::query()->where(['voucher_type' => 'stock_entry', 'voucher_id' => $transfer->id])->count(), 'Both warehouses are on the same stock account');
        $this->assertInSync();
    }

    public function test_an_earlier_dated_change_flows_through_a_transfer_to_the_other_warehouse(): void
    {
        $this->receive('03-01', '10', '1000');
        $this->entry(T::TRANSFER, '03-10', [['qty' => '5', 's_warehouse_id' => $this->main, 't_warehouse_id' => $this->shop]]);
        $sold = $this->entry(T::ISSUE, '03-12', [['qty' => '5', 's_warehouse_id' => $this->shop]]);
        $this->assertSame('5000.000', $sold->refresh()->total_value);

        $this->receive('02-20', '10', '500'); // FIFO: the transfer now takes the cheaper, older stock

        $this->assertBin($this->shop, '0', '0.000');
        $this->assertSame('-2500.000', (string) DB::table('stock_ledger_entries')->where(['voucher_type' => 'stock_entry', 'voucher_id' => $sold->id])->value('stock_value_difference'));
        $cost = GlEntry::query()->where(['voucher_type' => 'stock_entry', 'voucher_id' => $sold->id, 'account_id' => $this->account('5950')])->get();
        $this->assertSame('2500.000', bcsub($cost->sum('debit'), $cost->sum('credit'), 3), 'What the shop issued is corrected to 5 × 500');
        $this->assertBin($this->main, '15', '12500.000');
        $this->assertInSync();
    }

    public function test_an_imported_transfer_without_row_links_passes_the_change_to_the_same_item(): void
    {
        $lamp = $this->documents->create(DocType::named('item'), [
            'name' => 'LAMP', 'item_name' => 'Desk lamp', 'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => $this->uom('Piece'),
        ], $this->admin)->id;
        $this->receive('03-01', '10', '1000');
        $this->entry(T::RECEIPT, '03-01', [['item_id' => $lamp, 'qty' => '10', 'basic_rate' => '700', 't_warehouse_id' => $this->main]]);
        $transfer = $this->entry(T::TRANSFER, '03-10', [
            ['item_id' => $lamp, 'qty' => '4', 's_warehouse_id' => $this->main, 't_warehouse_id' => $this->shop],
            ['qty' => '5', 's_warehouse_id' => $this->main, 't_warehouse_id' => $this->shop],
        ]);
        // Rows imported from ERPNext have no link to the document row.
        DB::table('stock_ledger_entries')->where(['voucher_type' => 'stock_entry', 'voucher_id' => $transfer->id])->update(['voucher_detail_id' => null]);

        $this->receive('02-20', '10', '500');

        $this->assertBin($this->shop, '5', '2500.000');
        $lampBin = DB::table('bins')->where(['item_id' => $lamp, 'warehouse_id' => $this->shop])->first();
        $this->assertSame('2800.000', (string) $lampBin->stock_value, 'The lamps that arrived keep their own value');
        $this->assertInSync();
    }

    public function test_cancelling_a_receipt_that_later_stock_depends_on_is_refused(): void
    {
        $receipt = $this->receive('03-01', '10', '1000');
        $issue = $this->issue('03-05', '6');

        $this->assertRefused(fn () => $this->documents->cancel($receipt->refresh(), $this->admin), 'to -6 Piece');

        $this->documents->cancel($issue->refresh(), $this->admin);
        $this->documents->cancel($receipt->refresh(), $this->admin);
        $this->assertBin($this->main, '0', '0.000');
        $this->assertSame(2, DB::table('stock_ledger_entries')->where('is_cancelled', true)->count(), 'Movements are kept, marked cancelled');
        $this->assertInSync();
    }

    public function test_a_cancelled_issue_can_be_amended_and_submitted_again(): void
    {
        $this->receive('03-01', '3', '1000.001');
        $issue = $this->issue('03-02', '2');
        $this->documents->cancel($issue->refresh(), $this->admin);

        $again = $this->documents->submit($this->documents->amend($issue->refresh(), $this->admin), $this->admin);

        $this->assertSame('2000.002', $again->refresh()->total_value, 'Its cost is worked out again, not copied');
        $this->assertBin($this->main, '1', '1000.001');
    }

    public function test_quantities_in_other_units_are_converted(): void
    {
        $receipt = $this->entry(T::RECEIPT, '03-01', [['qty' => '2', 'uom_id' => $this->uom('Carton'), 'basic_rate' => '24000', 't_warehouse_id' => $this->main]]);

        $this->assertBin($this->main, '48', '48000.000');
        $this->assertSame(0, bccomp('48', (string) $this->documents->rows($receipt, 'items')->first()->transfer_qty, 6));
    }

    public function test_rows_are_checked_before_anything_moves(): void
    {
        try {
            $this->documents->create(DocType::named('stock_entry'), ['stock_entry_type' => T::TRANSFER, 'posting_date' => "{$this->y}-03-01", 'items' => [
                ['item_id' => $this->item, 'qty' => '1.5', 's_warehouse_id' => $this->main, 't_warehouse_id' => $this->main],
            ]], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame('Row 1: the two warehouses are the same. Choose where the stock goes.', $e->errors()['items.0.t_warehouse_id'][0]);
            $this->assertSame('Row 1: Piece is counted in whole numbers, so the quantity can\'t have decimals.', $e->errors()['items.0.qty'][0]);
        }

        try {
            $this->documents->create(DocType::named('stock_entry'), ['stock_entry_type' => T::RECEIPT, 'posting_date' => "{$this->y}-03-01", 'items' => [['item_id' => $this->item, 'qty' => '1']]], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame('Row 1: choose the To Warehouse (or a default above the table).', $e->errors()['items.0.t_warehouse_id'][0]);
            $this->assertSame('Row 1: enter the cost per unit of what is received.', $e->errors()['items.0.basic_rate'][0]);
        }
    }

    public function test_an_items_stock_unit_is_locked_once_it_has_moved(): void
    {
        $this->receive('03-01', '1', '1000');

        try {
            $this->documents->update(DocType::named('item')->newDocumentQuery()->find($this->item), ['stock_uom_id' => $this->uom('Box')], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringStartsWith('This item already has stock movements in its stock unit', $e->errors()['stock_uom_id'][0]);
        }
    }

    public function test_stock_balance_and_stock_ledger_reports(): void
    {
        $this->receive('03-01', '10', '1000');
        $this->issue('03-04', '3');

        $balance = app(StockBalanceReport::class)->run(['company_id' => $this->company->id, 'to_date' => "{$this->y}-12-31"], $this->admin);
        $this->assertSame(['FAN · Ceiling fan', '7', 'Piece', '7000.000'], [$balance->rows[0]['item'], $balance->rows[0]['qty'], $balance->rows[0]['uom'], $balance->rows[0]['value']]);
        $this->assertSame('7000.000', $balance->totals['value']);

        $earlier = app(StockBalanceReport::class)->run(['company_id' => $this->company->id, 'to_date' => "{$this->y}-03-02"], $this->admin);
        $this->assertSame('10', $earlier->rows[0]['qty'], 'As of an earlier date');

        $ledger = app(StockLedgerReport::class)->run(['company_id' => $this->company->id, 'from_date' => "{$this->y}-01-01", 'to_date' => "{$this->y}-12-31"], $this->admin);
        $this->assertSame([['10', null, '10 Piece'], [null, '3', '7 Piece']], array_map(fn ($r) => [$r['in'], $r['out'], $r['balance']], $ledger->rows));
    }

    public function test_reports_show_quantities_in_the_items_bigger_units_and_amounts_never_rounded(): void
    {
        $this->receive('03-01', '1251', '1000.333'); // 52 cartons of 24 and 3 pieces

        $balance = app(StockBalanceReport::class)->run(['company_id' => $this->company->id, 'to_date' => "{$this->y}-12-31"], $this->admin);
        $this->assertSame(['1251', '52 Carton, 3 Piece'], [$balance->rows[0]['qty'], $balance->rows[0]['in_units']]);
        $this->assertSame(['qty', 'uom', 'in_units'], array_slice(array_column($balance->columns, 'key'), 2, 3), 'Next to the stock unit');
        $value = collect($balance->columns)->firstWhere('key', 'value');
        $this->assertSame('1,251,416.583', ReportExporter::cell($balance->rows[0], $value, $balance), 'IQD has no decimals, but a real fraction is shown, not rounded');
        $this->assertSame('1,000.333', ReportExporter::cell($balance->rows[0], collect($balance->columns)->firstWhere('key', 'rate'), $balance));
        $this->assertSame('1,041.667', ReportExporter::cell(['rate' => '1041.666666667'], collect($balance->columns)->firstWhere('key', 'rate'), $balance), 'A rate stored with 9 decimals shows 3');

        $this->issue('03-02', '1251');
        $ledger = app(StockLedgerReport::class)->run(['company_id' => $this->company->id, 'from_date' => "{$this->y}-01-01", 'to_date' => "{$this->y}-12-31"], $this->admin);
        $this->assertSame(['52 Carton, 3 Piece', '0 Piece'], array_column($ledger->rows, 'in_units'));
        $report = new class extends StockBalanceReport
        {
            public function units(int $item, string $qty): ?string
            {
                return $this->inUnits($item, $qty, 'Piece');
            }
        };
        $this->assertSame(['0 Piece', '-1 Carton, 2 Piece'], [$report->units($this->item, '-0.000000'), $report->units($this->item, '-26')]);

        // An item without other units: no extra column.
        DB::table('item_uoms')->delete();
        $plain = app(StockBalanceReport::class)->run(['company_id' => $this->company->id, 'to_date' => "{$this->y}-03-01"], $this->admin);
        $this->assertNotContains('in_units', array_column($plain->columns, 'key'));
    }

    private function receive(string $monthDay, string $qty, string $rate): Document
    {
        return $this->entry(T::RECEIPT, $monthDay, [['qty' => $qty, 'basic_rate' => $rate, 't_warehouse_id' => $this->main]]);
    }

    private function issue(string $monthDay, string $qty): Document
    {
        return $this->entry(T::ISSUE, $monthDay, [['qty' => $qty, 's_warehouse_id' => $this->main]]);
    }

    private function entry(string $type, string $monthDay, array $rows): Document
    {
        $entry = $this->documents->create(DocType::named('stock_entry'), [
            'stock_entry_type' => $type, 'posting_date' => "{$this->y}-{$monthDay}",
            'items' => array_map(fn ($r) => $r + ['item_id' => $this->item], $rows),
        ], $this->admin);

        return $this->documents->submit($entry, $this->admin);
    }

    private function assertBin(int $warehouse, string $qty, string $value): void
    {
        $bin = DB::table('bins')->where(['item_id' => $this->item, 'warehouse_id' => $warehouse])->first();
        $this->assertSame(bcadd($qty, '0', 6), (string) $bin->actual_qty);
        $this->assertSame($value, (string) $bin->stock_value);
    }

    /** The stock account always equals the value of the stock. */
    private function assertInSync(): void
    {
        $gl = GlEntry::query()->where(['account_id' => $this->account('1140'), 'is_cancelled' => false])->selectRaw('coalesce(sum(debit),0) - coalesce(sum(credit),0) as b')->value('b');
        $this->assertSame(bcadd((string) DB::table('bins')->sum('stock_value'), '0', 3), bcadd((string) $gl, '0', 3));
    }

    private function account(string $number): int
    {
        return Account::query()->where(['company_id' => $this->company->id, 'account_number' => $number])->value('id');
    }

    private function uom(string $name): int
    {
        return (int) DB::table('uoms')->where('uom_name', $name)->value('id');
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
