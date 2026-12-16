<?php

namespace Tests\Feature\ErpNext;

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Tests\TenantTestCase;

/** A movement ERPNext left with no stock value (NLD's purchase return ACC-PINV-2026-00006), repaired after the import. */
class ErpNextStockRepairTest extends TenantTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ErpNextFixture::make();
        ErpNextFixture::withHistory();

        // Two of the ten tins go back to the supplier. ERPNext credits the stock account 22,000 but its stock
        // ledger row stays at 0 ("recalculate rate"), so the 8 left still carry 110,000: 13,750 each.
        $db = DB::connection(ErpNextFixture::CONNECTION);
        $db->table('tabPurchase Invoice')->insert(['name' => 'ACC-PINV-RET-2025-00009', 'company' => 'Sofia', 'creation' => '2025-02-15 10:00:00', 'modified' => '2025-02-15 10:00:00',
            'docstatus' => 1, 'supplier' => 'SUP-0001', 'posting_date' => '2025-02-15', 'due_date' => null, 'bill_no' => null, 'bill_date' => null, 'buying_price_list' => 'Standard Buying',
            'currency' => 'IQD', 'conversion_rate' => '1', 'update_stock' => 1, 'set_warehouse' => 'Sofia Center - S', 'cost_center' => 'Main - S', 'disable_rounded_total' => 0, 'remarks' => null,
            'total_qty' => '-2', 'total' => '-22000', 'net_total' => '-22000', 'total_taxes_and_charges' => '0', 'grand_total' => '-22000', 'rounded_total' => '-22000',
            'base_grand_total' => '-22000', 'base_rounded_total' => '-22000', 'outstanding_amount' => '0', 'is_return' => 1, 'return_against' => 'ACC-PINV-2025-00001']);
        $db->table('tabPurchase Invoice Item')->insert(['parent' => 'ACC-PINV-RET-2025-00009', 'idx' => 1, 'item_code' => 'MILK', 'item_name' => 'Aptamil 1', 'qty' => '-2', 'uom' => 'Nos',
            'conversion_factor' => '1', 'stock_qty' => '-2', 'price_list_rate' => '11000', 'discount_percentage' => '0', 'rate' => '11000', 'amount' => '-22000', 'net_amount' => '-22000',
            'expense_account' => 'Stock In Hand - S', 'warehouse' => 'Sofia Center - S', 'cost_center' => 'Main - S']);
        foreach ([['Creditors - S', '22000', '0', 'Supplier', 'SUP-0001'], ['Stock In Hand - S', '0', '22000', null, null]] as $n => $l) {
            $db->table('tabGL Entry')->insert(['name' => 'GL-RET-'.$n, 'company' => 'Sofia', 'is_cancelled' => 0, 'posting_date' => '2025-02-15', 'creation' => '2025-02-15 10:00:00',
                'voucher_type' => 'Purchase Invoice', 'voucher_no' => 'ACC-PINV-RET-2025-00009', 'fiscal_year' => '2025', 'account' => $l[0], 'cost_center' => 'Main - S', 'debit' => $l[1], 'credit' => $l[2],
                'account_currency' => 'IQD', 'debit_in_account_currency' => $l[1], 'credit_in_account_currency' => $l[2], 'remarks' => null, 'party_type' => $l[3], 'party' => $l[4]]);
        }
        $db->table('tabStock Ledger Entry')->insert(['name' => 'SLE-RET', 'company' => 'Sofia', 'is_cancelled' => 0, 'posting_date' => '2025-02-15', 'posting_time' => '10:00:00',
            'creation' => '2025-02-15 10:00:00', 'modified' => '2025-02-15 10:00:00', 'voucher_type' => 'Purchase Invoice', 'voucher_no' => 'ACC-PINV-RET-2025-00009', 'item_code' => 'MILK',
            'warehouse' => 'Sofia Center - S', 'actual_qty' => '-2', 'incoming_rate' => '0', 'qty_after_transaction' => '8', 'valuation_rate' => '13750', 'stock_value' => '110000',
            'stock_value_difference' => '0', 'stock_queue' => '[]', 'batch_no' => null, 'serial_and_batch_bundle' => null]);

        // So the sale of 4 that follows cost 55,000 in ERPNext instead of 44,000.
        $db->table('tabGL Entry')->where('voucher_no', 'ACC-SINV-2025-00005')->where('account', 'Cost of Goods Sold - S')->update(['debit' => '55000', 'debit_in_account_currency' => '55000']);
        $db->table('tabGL Entry')->where('voucher_no', 'ACC-SINV-2025-00005')->where('account', 'Stock In Hand - S')->update(['credit' => '55000', 'credit_in_account_currency' => '55000']);
        $db->table('tabStock Ledger Entry')->where('voucher_no', 'ACC-SINV-2025-00005')->update(['qty_after_transaction' => '4', 'stock_value' => '55000', 'stock_value_difference' => '-55000', 'valuation_rate' => '13750']);
    }

    public function test_a_movement_erpnext_left_unvalued_is_valued_and_the_later_costs_corrected(): void
    {
        $this->artisan('zanix:erpnext:import', ['subdomain' => 'sofia', '--connection' => ErpNextFixture::CONNECTION,
            '--admin-name' => 'Owner', '--admin-email' => 'owner@sofia.test', '--admin-password' => 'password-123'])->assertSuccessful();
        $tenant = Tenant::query()->whereHas('domains', fn ($q) => $q->where('domain', 'sofia'))->firstOrFail();
        $gl = fn () => $tenant->run(fn () => DB::table('gl_entries')->count());
        $before = $gl();

        $this->artisan('zanix:erpnext:repair-stock', ['subdomain' => 'sofia'])
            ->expectsOutputToContain('ACC-PINV-RET-2025-00009')->expectsOutputToContain('Nothing was saved')->assertSuccessful();
        $this->assertSame($before, $gl(), 'Without --apply nothing is saved');

        $this->artisan('zanix:erpnext:repair-stock', ['subdomain' => 'sofia', '--apply' => true])->expectsOutputToContain('Repaired')->assertSuccessful();

        $tenant->run(function () {
            $voucher = fn (string $type, string $name) => [$type, DB::table($type.'s')->where('name', $name)->value('id')];
            $stockGl = function (array $v) {
                return (string) DB::table('gl_entries')->join('accounts', 'accounts.id', '=', 'account_id')->where(['voucher_type' => $v[0], 'voucher_id' => $v[1], 'gl_entries.is_cancelled' => false, 'accounts.account_type' => 'Stock'])
                    ->selectRaw('sum(debit) - sum(credit) as b')->value('b');
            };
            $value = fn (array $v) => (string) DB::table('stock_ledger_entries')->where(['voucher_type' => $v[0], 'voucher_id' => $v[1], 'is_cancelled' => false])->sum('stock_value_difference');

            $return = $voucher('purchase_return', 'ACC-PINV-RET-2025-00009');
            $this->assertSame(['-22000.000', '-22000.000'], [$value($return), $stockGl($return)], 'The return takes out what ERPNext posted for it');

            $sale = $voucher('sales_invoice', 'ACC-SINV-2025-00005');
            $this->assertSame('-44000.000', $value($sale), '4 × 11,000');
            $this->assertSame('-44000.000', $stockGl($sale));
            $cost = DB::table('gl_entries')->join('accounts', 'accounts.id', '=', 'account_id')->where(['voucher_type' => 'sales_invoice', 'voucher_id' => $sale[1], 'gl_entries.is_cancelled' => false, 'accounts.account_name' => 'Cost of Goods Sold'])
                ->selectRaw('sum(debit) - sum(credit) as b')->value('b');
            $this->assertSame('44000.000', (string) $cost, 'ERPNext\'s 55,000 corrected');

            $stock = DB::table('gl_entries')->join('accounts', 'accounts.id', '=', 'account_id')->where(['accounts.account_type' => 'Stock', 'gl_entries.is_cancelled' => false])->selectRaw('sum(debit) - sum(credit) as b')->value('b');
            $this->assertSame(0, bccomp((string) $stock, (string) DB::table('stock_ledger_entries')->where('is_cancelled', false)->sum('stock_value_difference'), 3), 'The stock accounts equal the stock');
            $this->assertSame('0.000', (string) DB::table('gl_entries')->where('is_cancelled', false)->selectRaw('sum(debit) - sum(credit) as b')->value('b'), 'The books balance');
        });

        $this->artisan('zanix:erpnext:repair-stock', ['subdomain' => 'sofia', '--apply' => true])->expectsOutputToContain('Nothing to repair')->assertSuccessful();
    }
}
