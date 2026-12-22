<?php

namespace Tests\Feature\Selling;

use App\Inventory\Controllers\WarehouseController;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Reports\Selling\VanSalesReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class VanSalesTest extends MetadataTestCase
{
    private DocumentService $documents;

    private Document $van;

    private int $main;

    private int $fan;

    private int $vanCash;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');
        $cashAccount = Account::query()->create(['company_id' => $this->company->id, 'account_number' => '1116', 'account_name' => 'Van 1 Cash',
            'parent_account_id' => Account::query()->where(['company_id' => $this->company->id, 'account_number' => '1110'])->value('parent_account_id'), 'root_type' => 'Asset', 'account_type' => 'Cash']);
        $this->vanCash = $this->documents->create(DocType::named('payment_method'), ['method_name' => 'Van 1 Cash', 'company_id' => $this->company->id, 'account_id' => $cashAccount->id], $this->admin)->id;
        $this->van = $this->documents->create(DocType::named('warehouse'), ['warehouse_name' => 'Van 1', 'company_id' => $this->company->id, 'is_van' => true,
            'sales_rep' => 'Karwan', 'van_payment_method_id' => $this->vanCash, 'load_from_warehouse_id' => $this->main], $this->admin);
        $this->fan = $this->documents->create(DocType::named('item'), ['name' => 'FAN', 'item_name' => 'Fan', 'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'),
            'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
        $this->documents->submit($this->documents->create(DocType::named('stock_entry'), ['stock_entry_type' => 'Material Receipt', 'posting_date' => now()->toDateString(),
            'items' => [['item_id' => $this->fan, 'qty' => '10', 'basic_rate' => '40000', 't_warehouse_id' => $this->main]]], $this->admin), $this->admin);
    }

    public function test_a_vans_day_load_sell_collect_and_the_report(): void
    {
        $this->documents->submit($this->documents->create(DocType::named('stock_entry'), ['stock_entry_type' => 'Material Transfer', 'posting_date' => now()->toDateString(),
            'items' => [['item_id' => $this->fan, 'qty' => '6', 's_warehouse_id' => $this->main, 't_warehouse_id' => $this->van->id]]], $this->admin), $this->admin);
        $customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-SHOP', 'phone' => self::uniquePhone(), 'customer_name' => 'Corner Shop',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;

        $invoice = $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $customer, 'set_warehouse_id' => $this->van->id,
            'paid_now_method_id' => $this->vanCash, 'items' => [['item_id' => $this->fan, 'qty' => '2', 'rate' => '60000']]], $this->admin), $this->admin);

        $this->assertTrue((bool) $invoice->update_stock, 'A van sale always takes stock from the van');
        $this->assertSame('4.000000', (string) DB::table('bins')->where(['item_id' => $this->fan, 'warehouse_id' => $this->van->id])->value('actual_qty'));
        $this->assertSame('120000.000', WarehouseController::cashHeld($this->van));

        $report = app(VanSalesReport::class)->run(['company_id' => $this->company->id, 'warehouse_id' => $this->van->id, 'date' => now()->toDateString()], $this->admin);
        $this->assertSame(['0', '6', '2', '0', '0', '4'], [$report->rows[0]['opening'], $report->rows[0]['loaded'], $report->rows[0]['sold'], $report->rows[0]['unloaded'], $report->rows[0]['other'], $report->rows[0]['closing']]);
        $this->assertSame(['Sales from the van: 120,000 (net, before taxes).', 'Cash collected: 120,000. Cash the van holds now: 120,000.'], $report->notes);
    }

    public function test_unloading_and_handing_in_cash_make_drafts(): void
    {
        $this->documents->submit($this->documents->create(DocType::named('stock_entry'), ['stock_entry_type' => 'Material Transfer', 'posting_date' => now()->toDateString(),
            'items' => [['item_id' => $this->fan, 'qty' => '3', 's_warehouse_id' => $this->main, 't_warehouse_id' => $this->van->id]]], $this->admin), $this->admin);

        $actions = collect(app(WarehouseController::class)->actions())->keyBy('name');
        $unload = ($actions['unloadVan']->handler)($this->van, $this->admin, []);
        $this->assertSame([['3.000000000', $this->van->id, $this->main]], $this->documents->rows($unload, 'items')->map(fn ($r) => [(string) $r->qty, (int) $r->s_warehouse_id, (int) $r->t_warehouse_id])->all());

        $url = ($actions['loadVan']->handler)($this->van, $this->admin, []);
        $this->assertStringContainsString('to_warehouse_id='.$this->van->id, $url);

        $handIn = ($actions['handInCash']->handler)($this->van, $this->admin, ['account_id' => Account::query()->where(['company_id' => $this->company->id, 'account_number' => '1110'])->value('id'), 'amount' => '50000']);
        $this->assertSame('Cash Entry', $handIn->entry_type);
        $this->assertSame(0, $handIn->docstatus->value, 'A draft to submit when the money is counted');
    }

    public function test_a_van_is_a_normal_stock_warehouse(): void
    {
        try {
            $this->documents->create(DocType::named('warehouse'), ['warehouse_name' => 'Van 2', 'company_id' => $this->company->id, 'is_van' => true, 'is_group' => true], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('is_van', $e->errors());
        }
    }
}
