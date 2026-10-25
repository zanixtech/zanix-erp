<?php

namespace App\Demo;

use App\Metadata\DocumentService;
use App\Models\Company;
use App\Models\DocType;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The demo company's sample data (spec §9.1): a small appliance shop in Erbil,
 * with products, customers, a supplier, stock bought on a purchase invoice,
 * paid and unpaid sales, a till, a promotion and leads. Made through the
 * normal document service, so every number is posted as for a customer.
 */
class DemoSeeder
{
    public function __construct(private readonly DocumentService $documents) {}

    public function run(User $admin): void
    {
        $company = Company::query()->firstOrFail();
        $d = $this->documents;
        $id = fn (string $table, array $where) => DB::table($table)->where($where)->value('id');
        $products = $id('item_groups', ['item_group_name' => 'Products']) ?? DB::table('item_groups')->where('is_group', false)->value('id');
        $services = $id('item_groups', ['item_group_name' => 'Services']) ?? $products;
        $piece = $id('uoms', ['uom_name' => 'Piece']) ?? DB::table('uoms')->value('id');
        $hour = $id('uoms', ['uom_name' => 'Hour']) ?? $piece;
        $selling = $id('price_lists', ['selling' => true]);
        $warehouse = DB::table('warehouses')->where(['company_id' => $company->id, 'is_group' => false, 'is_transit' => false])->orderBy('id')->value('id');
        $cash = $id('payment_methods', ['company_id' => $company->id, 'method_name' => 'Cash']);
        $customerGroup = fn (string $name) => $id('customer_groups', ['customer_group_name' => $name]) ?? DB::table('customer_groups')->where('is_group', false)->value('id');

        $brands = $costs = [];
        foreach (['Bosch', 'Samsung', 'LG'] as $brand) {
            $brands[$brand] = $d->create(DocType::named('brand'), ['brand_name' => $brand], $admin)->id;
        }
        $items = [];
        foreach ([
            ['FAN-56', 'Ceiling fan 56"', 'Bosch', 45000, 65000],
            ['AC-18', 'Split air conditioner 18,000 BTU', 'Samsung', 420000, 560000],
            ['AC-24', 'Split air conditioner 24,000 BTU', 'LG', 520000, 690000],
            ['FRG-450', 'Refrigerator 450 L', 'Samsung', 610000, 790000],
            ['WM-8', 'Washing machine 8 kg', 'LG', 380000, 495000],
            ['MW-25', 'Microwave oven 25 L', 'Bosch', 85000, 120000],
            ['KTL-17', 'Electric kettle 1.7 L', 'Bosch', 14000, 22000],
            ['TV-55', 'Smart TV 55"', 'Samsung', 520000, 699000],
        ] as $n => [$code, $name, $brand, $cost, $price]) {
            $items[$code] = $d->create(DocType::named('item'), ['name' => $code, 'item_name' => $name, 'item_group_id' => $products, 'stock_uom_id' => $piece,
                'brand_id' => $brands[$brand], 'barcodes' => [['barcode' => '62690'.str_pad((string) ($n + 1), 8, '0', STR_PAD_LEFT)]]], $admin)->id;
            $d->create(DocType::named('item_price'), ['item_id' => $items[$code], 'price_list_id' => $selling, 'price_list_rate' => (string) $price], $admin);
            $costs[$code] = $cost;
        }
        $install = $d->create(DocType::named('item'), ['name' => 'INSTALL', 'item_name' => 'Installation', 'item_group_id' => $services, 'stock_uom_id' => $hour, 'is_stock_item' => false], $admin)->id;
        $d->create(DocType::named('item_price'), ['item_id' => $install, 'price_list_id' => $selling, 'price_list_rate' => '25000'], $admin);

        $supplier = $d->create(DocType::named('supplier'), ['name' => 'S-ROJ', 'supplier_name' => 'Roj Electronics Wholesale',
            'supplier_group_id' => DB::table('supplier_groups')->where('is_group', false)->value('id')], $admin)->id;
        $d->submit($d->create(DocType::named('purchase_invoice'), ['supplier_id' => $supplier, 'posting_date' => now()->startOfMonth()->toDateString(), 'update_stock' => true,
            'set_warehouse_id' => $warehouse, 'items' => collect($items)->map(fn ($item, $code) => ['item_id' => $item, 'qty' => '12', 'rate' => (string) $costs[$code], 'warehouse_id' => $warehouse])->values()->all()], $admin), $admin);

        $customers = [];
        foreach ([['WALK-IN', 'Walk-in customer', 'Individual', null], ['C-JAFF', 'Jaff Home Furnishing', 'Commercial', '07501234567'],
            ['C-NAZ', 'Naz Hotel', 'Commercial', '07701112233'], ['C-SARA', 'Sara Ahmed', 'Individual', '07509876543']] as [$code, $name, $group, $phone]) {
            $customers[$code] = $d->create(DocType::named('customer'), array_filter(['name' => $code, 'customer_name' => $name, 'customer_group_id' => $customerGroup($group),
                'party_type' => $group === 'Commercial' ? 'Company' : 'Individual', 'phone' => $phone]), $admin)->id;
        }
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
