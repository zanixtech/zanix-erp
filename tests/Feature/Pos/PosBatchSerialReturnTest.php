<?php

namespace Tests\Feature\Pos;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Feature\Metadata\MetadataTestCase;

class PosBatchSerialReturnTest extends MetadataTestCase
{
    private const HOST = 'http://acme.zanix.test/pos-api';

    private DocumentService $documents;

    private Document $profile;

    private Document $shift;

    private int $main;

    private int $cash;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');
        $this->cash = (int) DB::table('payment_methods')->where('method_name', 'Cash')->value('id');
        $walkIn = $this->documents->create(DocType::named('customer'), ['name' => 'WALK-IN', 'is_walk_in' => true, 'customer_name' => 'Walk-in',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        $this->profile = $this->documents->create(DocType::named('pos_profile'), ['profile_name' => 'Pharmacy till', 'company_id' => $this->company->id,
            'warehouse_id' => $this->main, 'customer_id' => $walkIn, 'cash_method_id' => $this->cash], $this->admin);
        $this->shift = $this->documents->create(DocType::named('pos_shift'), ['pos_profile_id' => $this->profile->id, 'counts' => [['payment_method_id' => $this->cash, 'opening_amount' => '0']]], $this->admin);
    }

    public function test_batches_leave_earliest_expiry_first_and_never_expired(): void
    {
        $medicine = $this->item('PANADOL', 'Panadol', ['has_batch_no' => true], '5000');
        $later = $this->batch($medicine, 'B-LATER', now()->addDays(60)->toDateString());
        $sooner = $this->batch($medicine, 'B-SOONER', now()->addDays(10)->toDateString());
        $expired = $this->batch($medicine, 'B-OLD', now()->subDay()->toDateString());
        $this->receive([[$medicine, '2', $later], [$medicine, '3', $sooner]]);
        DB::table('stock_ledger_entries')->insert(['company_id' => $this->company->id, 'item_id' => $medicine, 'warehouse_id' => $this->main, 'posting_date' => now()->subDays(5)->toDateString(),
            'voucher_type' => 'stock_entry', 'voucher_id' => 0, 'voucher_no' => 'OLD-STOCK', 'actual_qty' => '5', 'batch_id' => $expired, 'created_at' => now(), 'updated_at' => now()]); // expired stock on the shelf

        $sale = $this->sell([['item_id' => $medicine, 'qty' => '4']], '20000')->assertOk();
        $lines = DB::table('sales_invoice_items')->where('parent_id', $sale->json('id'))->orderBy('idx')->get(['batch_id', 'qty']);
        $this->assertSame([[$sooner, '3.000000'], [$later, '1.000000']], $lines->map(fn ($l) => [(int) $l->batch_id, (string) $l->qty])->all(), 'The sooner batch first, the expired one never');

        $this->sell([['item_id' => $medicine, 'qty' => '2']], '10000')->assertUnprocessable()->assertJsonPath('errors.lines.0', 'Only 1 of Panadol is in stock here in batches that haven\'t expired.');
    }

    public function test_serial_items_are_sold_by_their_serial_number(): void
    {
        $phone = $this->item('PHONE', 'Galaxy A15', ['has_serial_no' => true], '250000');
        $this->documents->submit($this->documents->create(DocType::named('stock_entry'), ['stock_entry_type' => 'Material Receipt', 'posting_date' => now()->toDateString(),
            'items' => [['item_id' => $phone, 'qty' => '2', 'basic_rate' => '200000', 't_warehouse_id' => $this->main, 'serial_nos' => "IMEI-1\nIMEI-2"]]], $this->admin), $this->admin);

        $serials = $this->getJson(self::HOST."/catalogue/{$this->profile->id}")->json('serials');
        $this->assertEqualsCanonicalizing([['IMEI-1', $phone], ['IMEI-2', $phone]], $serials);

        $this->sell([['item_id' => $phone, 'qty' => '1', 'serial_nos' => ['IMEI-2']]], '250000')->assertOk();
        $this->assertSame([['IMEI-1', $phone]], $this->getJson(self::HOST."/catalogue/{$this->profile->id}")->json('serials'), 'The sold phone left the till\'s list');
    }

    public function test_a_return_without_a_receipt_needs_a_managers_pin_even_for_an_admin(): void
    {
        $fan = $this->item('FAN', 'Ceiling fan', [], '60000');
        $this->receive([[$fan, '1', null]]);
        $roles = app(RoleManager::class);
        $managers = $roles->create('Shop Manager');
        $roles->setControls($managers, null, true);
        $manager = app(UserManager::class)->create(['name' => 'Manager Hawre', 'email' => 'manager@acme.test', 'password' => 'secret-secret-1']);
        $manager->roles()->attach($managers);
        $manager->forceFill(['approval_pin' => Hash::make('4321')])->save();

        $refund = ['client_id' => (string) Str::uuid(), 'without_receipt' => true, 'payment_method_id' => $this->cash, 'lines' => [['item_id' => $fan, 'qty' => '1']]];
        $this->postJson(self::HOST."/shifts/{$this->shift->id}/refund", $refund)->assertUnprocessable()
            ->assertJsonPath('errors.approval_pin.0', fn (string $m) => str_contains($m, 'The customer has no receipt.'));
        $this->assertSame(0, DB::table('sales_returns')->count(), 'Nothing half-saved');

        $this->postJson(self::HOST."/shifts/{$this->shift->id}/refund", $refund + ['approval_pin' => '4321'])->assertOk()->assertJsonPath('grand_total', '60000.000');
        $return = DB::table('sales_returns')->first();
        $this->assertSame([true, 'Manager Hawre', null], [(bool) $return->without_receipt, $return->approved_by, $return->return_against_id]);
        $this->assertSame('2.000000', (string) DB::table('bins')->where(['item_id' => $fan, 'warehouse_id' => $this->main])->value('actual_qty'), 'Back into stock');
    }

    private function item(string $code, string $name, array $extra, string $price): int
    {
        $id = $this->documents->create(DocType::named('item'), $extra + ['name' => $code, 'item_name' => $name,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
        $this->documents->create(DocType::named('item_price'), ['item_id' => $id, 'price_list_id' => DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id'), 'price_list_rate' => $price], $this->admin);

        return $id;
    }

    private function batch(int $item, string $number, string $expiry): int
    {
        return $this->documents->create(DocType::named('batch'), ['item_id' => $item, 'batch_no' => $number, 'expiry_date' => $expiry], $this->admin)->id;
    }

    /** @param list<array{0: int, 1: string, 2: ?int}> $rows item, qty, batch */
    private function receive(array $rows): void
    {
        $this->documents->submit($this->documents->create(DocType::named('stock_entry'), ['stock_entry_type' => 'Material Receipt', 'posting_date' => now()->toDateString(),
            'items' => array_map(fn ($r) => array_filter(['item_id' => $r[0], 'qty' => $r[1], 'basic_rate' => '1000', 't_warehouse_id' => $this->main, 'batch_id' => $r[2]]), $rows)], $this->admin), $this->admin);
    }

    private function sell(array $lines, string $cash)
    {
        return $this->postJson(self::HOST."/shifts/{$this->shift->id}/checkout", ['client_id' => (string) Str::uuid(), 'lines' => $lines,
            'payments' => [['payment_method_id' => $this->cash, 'amount' => $cash]]]);
    }
}
