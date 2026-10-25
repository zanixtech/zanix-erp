<?php

namespace App\Demo;

use App\Metadata\DocumentService;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Setting;
use App\Models\User;
use App\Setup\SampleData;
use Illuminate\Support\Facades\DB;

/**
 * The demo company's sample data (spec §9.1): a small appliance shop in Erbil,
 * the setup wizard's sample records (SampleData), stock bought on a purchase invoice,
 * paid and unpaid sales, a till, a promotion and leads. Made through the
 * normal document service, so every number is posted as for a customer.
 */
class DemoSeeder
{
    public function __construct(private readonly DocumentService $documents, private readonly SampleData $sample) {}

    public function run(User $admin): void
    {
        $company = Company::query()->firstOrFail();
        $d = $this->documents;
        $id = fn (string $table, array $where) => DB::table($table)->where($where)->value('id');
        $warehouse = DB::table('warehouses')->where(['company_id' => $company->id, 'is_group' => false, 'is_transit' => false])->orderBy('id')->value('id');
        $cash = $id('payment_methods', ['company_id' => $company->id, 'method_name' => 'Cash']);
        $selling = $id('price_lists', ['selling' => true]);

        ['items' => $items, 'costs' => $costs, 'install' => $install, 'supplier' => $supplier, 'customers' => $customers, 'brands' => $brands] = $this->sample->create($admin);
        Setting::put(SampleData::KEY, null); // the demo's records are not the customer's to delete

        $d->submit($d->create(DocType::named('purchase_invoice'), ['supplier_id' => $supplier, 'posting_date' => now()->startOfMonth()->toDateString(), 'update_stock' => true,
            'set_warehouse_id' => $warehouse, 'items' => collect($items)->map(fn ($item, $code) => ['item_id' => $item, 'qty' => '12', 'rate' => (string) $costs[$code], 'warehouse_id' => $warehouse])->values()->all()], $admin), $admin);

        foreach ([
            ['C-JAFF', ['AC-18' => 4, 'INSTALL' => 4], 10, false], ['C-NAZ', ['TV-55' => 6, 'FRG-450' => 2], 7, true], ['C-SARA', ['WM-8' => 1, 'KTL-17' => 2], 4, true],
            ['WALK-IN', ['FAN-56' => 2, 'MW-25' => 1], 2, true], ['C-JAFF', ['AC-24' => 2, 'INSTALL' => 2], 1, false],
        ] as [$customer, $lines, $daysAgo, $paid]) {
            $d->submit($d->create(DocType::named('sales_invoice'), array_filter(['customer_id' => $customers[$customer], 'posting_date' => now()->subDays($daysAgo)->toDateString(),
                'update_stock' => true, 'set_warehouse_id' => $warehouse, 'paid_now_method_id' => $paid ? $cash : null,
                'items' => collect($lines)->map(fn ($qty, $code) => ['item_id' => $code === 'INSTALL' ? $install : $items[$code], 'qty' => (string) $qty, 'warehouse_id' => $warehouse])->values()->all()]), $admin), $admin);
        }

        $d->create(DocType::named('pos_profile'), ['profile_name' => 'Demo shop till', 'company_id' => $company->id, 'warehouse_id' => $warehouse,
            'customer_id' => $customers['WALK-IN'], 'cash_method_id' => $cash, 'price_list_id' => $selling], $admin);
        $d->create(DocType::named('pricing_rule'), ['title' => '10% off Bosch this month', 'company_id' => $company->id, 'applies_to' => 'Selling', 'apply_on' => 'Brand',
            'brand_id' => $brands['Bosch'], 'rule_type' => 'Discount %', 'discount_percentage' => '10', 'valid_from' => now()->startOfMonth()->toDateString(),
            'valid_upto' => now()->endOfMonth()->toDateString()], $admin);
        foreach ([['Hawre Ali', 'Erbil Rotana Hotel', '07502223344', 'Interested', 'Phone call', 4500000, 2], ['Shilan Omar', 'Shilan Cafe', '07703334455', 'New', 'Instagram', 900000, 0],
            ['Dara Kamal', null, '07504445566', 'Contacted', 'Walk-in', 650000, 5], ['Rozh Qadir', 'Rozh Clinic', '07505556677', 'Quotation Sent', 'Referral', 2200000, 1]] as [$person, $org, $phone, $stage, $source, $value, $followUp]) {
            $d->create(DocType::named('lead'), array_filter(['lead_name' => $person, 'organisation' => $org, 'phone' => $phone, 'stage' => $stage, 'source' => $source,
                'expected_value' => (string) $value, 'company_id' => $company->id, 'next_follow_up' => now()->addDays($followUp)->toDateString()]), $admin);
        }
    }
}
