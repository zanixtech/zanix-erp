<?php

namespace Tests\Feature\ErpNext;

use App\Console\Commands\ImportErpNext;
use App\Models\Setting;
use App\Models\Tenant;
use App\Setup\SetupWizard;
use Illuminate\Support\Facades\DB;
use Tests\TenantTestCase;

class ErpNextImportTest extends TenantTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ErpNextFixture::make();
    }

    public function test_a_company_comes_over_with_its_own_chart_masters_and_ids(): void
    {
        $this->import()->assertSuccessful();

        $tenant = $this->tenant();
        $tenant->run(function () {
            $company = DB::table('companies')->sole();
            $this->assertSame(['Sofia', 'S', '300-1', 'Moving Average'], [$company->name, $company->abbreviation, $company->tax_id, $company->stock_valuation_method]);
            $account = fn (?int $id) => DB::table('accounts')->where('id', $id)->value('account_name');
            $this->assertSame(['Debtors', 'Creditors', 'Stock In Hand', 'Cost of Goods Sold', 'Sales', 'Retained Earnings', 'Temporary Opening'], [
                $account($company->default_receivable_account_id), $account($company->default_payable_account_id), $account($company->default_inventory_account_id),
                $account($company->default_cogs_account_id), $account($company->default_income_account_id), $account($company->retained_earnings_account_id), $account($company->opening_stock_account_id),
            ]);
            $this->assertSame(18, DB::table('accounts')->count(), 'Exactly ERPNext\'s chart, no template accounts next to it');
            $this->assertSame(['1110', 'Income Account', null, false], [
                DB::table('accounts')->where('account_name', 'Cash')->value('account_number'), DB::table('accounts')->where('account_name', 'Sales')->value('account_type'),
                DB::table('accounts')->where('account_name', 'Round Off')->value('account_type'), (bool) DB::table('accounts')->where('account_name', 'Round Off')->value('is_enabled'),
            ]);
            $this->assertSame('USD', DB::table('currencies')->where('id', DB::table('accounts')->where('account_name', 'Cash USD')->value('account_currency_id'))->value('code'));
            $this->assertSame('Main - S', DB::table('cost_centers')->where('id', $company->default_cost_center_id)->value('cost_center_name'));
            $this->assertSame(['2025', '2026'], DB::table('fiscal_years')->orderBy('year_start_date')->pluck('year_name')->all(), 'Another company\'s year is left out');
            $this->assertSame(['All Warehouses - S', 'Goods In Transit - S', 'Sofia Center - S'], DB::table('warehouses')->orderBy('warehouse_name')->pluck('warehouse_name')->all());
            $this->assertSame([null, null, 'Stock In Hand'], DB::table('warehouses')->leftJoin('accounts', 'accounts.id', '=', 'warehouses.account_id')->orderBy('warehouse_name')->pluck('accounts.account_name')->all(), 'Each warehouse keeps its ERPNext stock account');
            $this->assertTrue((bool) DB::table('warehouses')->where('warehouse_name', 'Goods In Transit - S')->value('is_transit'));
            $this->assertSame(['Standard Buying', 'Standard Selling'], DB::table('price_lists')->orderBy('price_list_name')->pluck('price_list_name')->all());

            $milk = DB::table('items')->where('name', 'MILK')->sole();
            $this->assertSame(['Aptamil 1', null, true], [$milk->item_name, $milk->description, (bool) $milk->has_batch_no], 'A description that repeats the name is dropped');
            $this->assertSame("128 pieces\nsize 4", DB::table('items')->where('name', 'DIAPER')->value('description'));
            $this->assertFalse((bool) DB::table('items')->where('name', 'WRAP')->value('is_enabled'));
            $this->assertSame([['Box', '12.000000000']], DB::table('item_uoms')->join('uoms', 'uoms.id', '=', 'item_uoms.uom_id')->where('parent_id', $milk->id)->get(['uom_name', 'conversion_factor'])->map(fn ($r) => [$r->uom_name, $r->conversion_factor])->all());
            $this->assertSame(['8690000000017'], DB::table('item_barcodes')->where('parent_id', $milk->id)->pluck('barcode')->all());
            $this->assertSame(['8690000000024'], DB::table('item_barcodes')->where('parent_id', DB::table('items')->where('name', 'DIAPER')->value('id'))->pluck('barcode')->all(), 'A barcode stays with the first item that has it');
            $this->assertSame([['15000.000', null], ['170000.500', 'Box']], DB::table('item_prices')->leftJoin('uoms', 'uoms.id', '=', 'item_prices.uom_id')->orderBy('price_list_rate')
                ->get(['price_list_rate', 'uom_name'])->map(fn ($r) => [$r->price_list_rate, $r->uom_name])->all(), 'Rounded to 3 decimals; a supplier-only price is left out');

            $retail = DB::table('customer_groups')->where('customer_group_name', 'Retail')->value('id');
            $this->assertSame((int) $retail, (int) DB::table('customers')->where('name', 'CUST-0001')->value('customer_group_id'), 'No group in ERPNext: the default customer group');
            $local = DB::table('customers')->where('name', 'CUST-0001')->sole();
            $this->assertSame(['0750 999 8877', 'shop@local.example', "60m Street\nErbil"], [$local->phone, $local->email, $local->address], 'Phone, email and address from the customer\'s ERPNext address');
            $customer = DB::table('customers')->where('name', 'CUST-0002')->sole();
            $this->assertSame(['کۆمپانیای البیلاد', 'Individual', '400-2', '0750 111 2233', null, "Gulan St.\nErbil"], [$customer->customer_name, $customer->party_type, $customer->tax_id, $customer->phone, $customer->email, $customer->address]);
            $supplier = DB::table('suppliers')->where('name', 'SUP-0001')->sole();
            $territory = DB::table('territories')->where('id', $customer->territory_id)->sole();
            $this->assertSame(['Erbil Zone 1', 'Erbil'], [$territory->territory_name, DB::table('territories')->where('id', $territory->parent_territory_id)->value('territory_name')], 'Territories come over as a tree');
            $this->assertNull($local->territory_id);
            $debtors = (int) DB::table('accounts')->where('account_name', 'Debtors')->value('id');
            $this->assertSame([$debtors], DB::table('customer_accounts')->where('parent_id', $customer->id)->pluck('receivable_account_id')->map(fn ($v) => (int) $v)->all(),
                'The customer\'s own receivable account in this company (not another company\'s)');
            $erbil = DB::table('territory_accounts')->where('parent_id', DB::table('territories')->where('territory_name', 'Erbil')->value('id'))->sole();
            $this->assertSame([$debtors, 'Sales', 'Cost of Goods Sold', null, 'Sofia Center - S', '5.000000000'], [(int) $erbil->receivable_account_id,
                DB::table('accounts')->where('id', $erbil->income_account_id)->value('account_name'), DB::table('accounts')->where('id', $erbil->cogs_account_id)->value('account_name'),
                $erbil->discount_account_id, DB::table('warehouses')->where('id', $erbil->warehouse_id)->value('warehouse_name'), (string) $erbil->discount_percentage], 'NLD\'s territory accounts');
            $this->assertSame(['Nutri Holland', 'sales@nutri.example', 'USD'], [$supplier->supplier_name, $supplier->email, DB::table('currencies')->where('id', $supplier->default_currency_id)->value('code')]);
            $this->assertSame(['Cash'], DB::table('payment_methods')->pluck('method_name')->all(), 'Cheque has no account for Sofia in ERPNext');
            $this->assertSame((int) DB::table('payment_methods')->where('method_name', 'Cash')->value('id'), (int) $erbil->payment_method_id,
                'The territory\'s cash account: the payment method already on it, not a second one');
            $this->assertSame(['Rebin'], DB::table('sales_persons')->pluck('person_name')->all());
            $this->assertSame('Rebin', DB::table('customers')->join('sales_persons', 'sales_persons.id', '=', 'customers.sales_person_id')->where('customers.name', 'CUST-0002')->value('person_name'),
                'Their usual salesperson, from their Sales Team');
            $this->assertSame(['B-001'], DB::table('batches')->pluck('batch_no')->all(), 'Batches of items that stopped keeping them stay behind');
            $this->assertFalse((bool) Setting::get(SetupWizard::PENDING));
            $this->assertEquals(['erpnext' => '15.108.3', 'frappe' => '15.108.0'], Setting::get(ImportErpNext::SETTING)['versions']);
        });
    }

    public function test_running_again_adds_only_what_is_missing_and_never_mixes_companies(): void
    {
        $this->import()->assertSuccessful();
        $count = fn () => $this->tenant()->run(fn () => [DB::table('items')->count(), DB::table('customers')->count(), DB::table('item_prices')->count(), DB::table('accounts')->count()]);
        $before = $count();

        $this->import()->expectsOutputToContain('Continuing sofia')->assertSuccessful();
        $this->assertSame($before, $count());

        DB::connection(ErpNextFixture::CONNECTION)->table('tabCompany')->update(['name' => 'Other Co']);
        $this->import()->expectsOutputToContain('was made from ERPNext company "Sofia", not "Other Co"')->assertFailed();
    }

    public function test_a_new_customer_needs_its_administrator_and_an_address_that_is_free(): void
    {
        $this->artisan('zanix:erpnext:import', ['subdomain' => 'sofia', '--connection' => ErpNextFixture::CONNECTION])
            ->expectsOutputToContain('A new customer needs --admin-name.')->assertFailed();

        $this->provisionTenant('acme');
        $this->artisan('zanix:erpnext:import', ['subdomain' => 'acme', '--connection' => ErpNextFixture::CONNECTION])
            ->expectsOutputToContain('acme already exists and wasn\'t made by this tool.')->assertFailed();
    }

    private function import()
    {
        return $this->artisan('zanix:erpnext:import', ['subdomain' => 'sofia', '--connection' => ErpNextFixture::CONNECTION,
            '--admin-name' => 'Sofia Admin', '--admin-email' => 'admin@sofia.test', '--admin-password' => 'a-long-password-1']);
    }

    private function tenant(): Tenant
    {
        return Tenant::query()->whereHas('domains', fn ($q) => $q->where('domain', 'sofia'))->firstOrFail();
    }
}
