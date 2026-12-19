<?php

namespace Tests\Feature\Inventory;

use App\Inventory\InventoryDocTypes as T;
use App\Metadata\DocumentService;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metadata\MetadataTestCase;

/** The stock entry form fills its lines as they are typed, and what it shows is what submitting posts. */
class StockEntryFormTest extends MetadataTestCase
{
    private const URL = 'http://acme.zanix.test/next/d/stock_entry/calculate';

    private DocumentService $documents;

    private int $item;

    private int $box;

    private int $main;

    private int $shop;

    private int $transit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->box = (int) DB::table('uoms')->where('uom_name', 'Box')->value('id');
        $this->item = $this->documents->create(DocType::named('item'), ['name' => 'BOX', 'item_name' => 'Tile box',
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => $this->box], $this->admin)->id;
        $this->main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');
        $this->transit = (int) DB::table('warehouses')->where('is_transit', true)->value('id');
        $this->shop = $this->documents->create(DocType::named('warehouse'), ['warehouse_name' => 'Sulaymaniyah Shop', 'company_id' => $this->company->id,
            'parent_warehouse_id' => DB::table('warehouses')->where('warehouse_name', 'like', 'All Warehouses%')->value('id')], $this->admin)->id;

        $this->submit(T::RECEIPT, [['qty' => '100', 'basic_rate' => '20000', 't_warehouse_id' => $this->main]]);
    }

    public function test_choosing_an_item_fills_its_line_before_saving(): void
    {
        $this->actingAs($this->admin);
        $company = Company::query()->findOrFail($this->company->id);
        $answer = $this->postJson(self::URL, ['values' => ['stock_entry_type' => T::ISSUE, 'company_id' => $company->id, 'posting_date' => now()->toDateString(),
            'from_warehouse_id' => $this->main, 'items' => [['item_id' => $this->item, 'qty' => '10']]]])->assertOk()->json();

        $row = $answer['values']['items'][0];
        $this->assertSame([$this->box, $this->main, null], [(int) $row['uom_id'], (int) $row['s_warehouse_id'], $row['t_warehouse_id']], 'Its stock unit, and the warehouse above the table');
        $this->assertSame([(int) $company->stock_adjustment_account_id, (int) $company->default_cost_center_id], [(int) $row['expense_account_id'], (int) $row['cost_center_id']]);
        $this->assertSame([0, 0], [bccomp('20000', (string) $row['basic_rate'], 6), bccomp('200000', (string) $row['amount'], 3)], 'What it costs at the warehouse\'s rate');
        $this->assertSame(0, bccomp('200000', (string) $answer['values']['total_value'], 3));
        $this->assertContains('uom_id', $answer['rowFills']['items']);
        $this->assertSame('Box', $answer['labels']['items.uom_id'][(string) $this->box] ?? null, 'The unit shows by name');
        $this->assertSame(0, DB::table('stock_entries')->where('docstatus', 0)->count(), 'Nothing saved');

        $receipt = $this->postJson(self::URL, ['values' => ['stock_entry_type' => T::RECEIPT, 'company_id' => $company->id, 'to_warehouse_id' => $this->shop,
            'items' => [['item_id' => $this->item, 'qty' => '2']]]])->json('values.items.0');
        $this->assertSame([$this->shop, null, null], [(int) $receipt['t_warehouse_id'], $receipt['s_warehouse_id'], $receipt['basic_rate']], 'A receipt waits for its cost');
    }

    public function test_an_issue_shows_its_cost_as_a_draft_and_posts_it_on_submit(): void
    {
        $company = Company::query()->findOrFail($this->company->id);
        $draft = $this->documents->create(DocType::named('stock_entry'), ['stock_entry_type' => T::ISSUE, 'posting_date' => now()->toDateString(),
            'items' => [['item_id' => $this->item, 'qty' => '10', 's_warehouse_id' => $this->main]]], $this->admin);
        $this->assertSame(0, bccomp('200000', (string) $draft->total_value, 3));
        $this->assertSame(0, bccomp('20000', (string) $this->documents->rows($draft, 'items')->first()->basic_rate, 6));

        $this->documents->submit($draft, $this->admin);
        $gl = DB::table('gl_entries')->where(['voucher_type' => 'stock_entry', 'voucher_id' => $draft->id, 'is_cancelled' => false]);
        $this->assertSame(0, bccomp('200000', (string) (clone $gl)->where('account_id', $company->stock_adjustment_account_id)->sum('debit'), 3));
        $this->assertSame(0, bccomp('200000', (string) (clone $gl)->where('account_id', $company->default_inventory_account_id)->sum('credit'), 3));
        $this->assertSame(0, bccomp('200000', (string) $draft->refresh()->total_value, 3));
    }

    public function test_a_transfer_through_transit_keeps_where_it_goes_and_can_go_straight_again(): void
    {
        // As the form sends it: the line shows the transit warehouse it filled in, the header says where the goods go.
        $draft = $this->documents->create(DocType::named('stock_entry'), ['stock_entry_type' => T::TRANSFER, 'posting_date' => now()->toDateString(),
            'from_warehouse_id' => $this->main, 'to_warehouse_id' => $this->shop, 'add_to_transit' => true,
            'items' => [['item_id' => $this->item, 'qty' => '5', 's_warehouse_id' => $this->main, 't_warehouse_id' => $this->transit]]], $this->admin);
        $row = $this->documents->rows($draft, 'items')->first();
        $this->assertSame([$this->transit, $this->shop], [(int) $row->t_warehouse_id, (int) $row->final_warehouse_id]);

        $straight = $this->documents->update($draft, ['add_to_transit' => false], $this->admin);
        $row = $this->documents->rows($straight, 'items')->first();
        $this->assertSame([$this->shop, null], [(int) $row->t_warehouse_id, $row->final_warehouse_id], 'Not to the transit warehouse with nobody waiting for it');
    }

    private function submit(string $type, array $rows): Document
    {
        $entry = $this->documents->create(DocType::named('stock_entry'), [
            'stock_entry_type' => $type, 'posting_date' => now()->toDateString(),
            'items' => array_map(fn ($r) => $r + ['item_id' => $this->item], $rows),
        ], $this->admin);

        return $this->documents->submit($entry, $this->admin);
    }
}
