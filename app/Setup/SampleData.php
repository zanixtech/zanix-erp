<?php

namespace App\Setup;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\Setting;
use App\Models\User;
use App\Notices\Notice;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Example records to try Zanix with (spec §5.1): brands, items with prices
 * and barcodes, customers and a supplier, made through the document service.
 * Each one is remembered, so the customer can delete them all later; records
 * already used on a document are kept and counted. The demo builds on them.
 */
class SampleData
{
    public const KEY = 'sample_data';

    public function __construct(private readonly DocumentService $documents) {}

    public static function exists(): bool
    {
        return (bool) Setting::get(self::KEY);
    }

    /** @return array{items: array<string, int>, costs: array<string, int>, install: int, supplier: int, customers: array<string, int>, brands: array<string, int>} */
    public function create(User $admin): array
    {
        $d = $this->documents;
        $made = [];
        $make = function (string $doctype, array $input) use ($d, $admin, &$made): int {
            $id = $d->create(DocType::named($doctype), $input, $admin)->id;
            $made[] = [$doctype, $id];

            return $id;
        };
        $id = fn (string $table, array $where) => DB::table($table)->where($where)->value('id');
        $products = $id('item_groups', ['item_group_name' => 'Products']) ?? DB::table('item_groups')->where('is_group', false)->value('id');
        $services = $id('item_groups', ['item_group_name' => 'Services']) ?? $products;
        $piece = $id('uoms', ['uom_name' => 'Piece']) ?? DB::table('uoms')->value('id');
        $hour = $id('uoms', ['uom_name' => 'Hour']) ?? $piece;
        $selling = $id('price_lists', ['selling' => true]);
        $customerGroup = fn (string $name) => $id('customer_groups', ['customer_group_name' => $name]) ?? DB::table('customer_groups')->where('is_group', false)->value('id');

        $brands = $items = $costs = $customers = [];
        foreach (['Bosch', 'Samsung', 'LG'] as $brand) {
            $brands[$brand] = $make('brand', ['brand_name' => $brand]);
        }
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
            $items[$code] = $make('item', ['name' => $code, 'item_name' => $name, 'item_group_id' => $products, 'stock_uom_id' => $piece,
                'brand_id' => $brands[$brand], 'barcodes' => [['barcode' => '62690'.str_pad((string) ($n + 1), 8, '0', STR_PAD_LEFT)]]]);
            $selling && $make('item_price', ['item_id' => $items[$code], 'price_list_id' => $selling, 'price_list_rate' => (string) $price]);
            $costs[$code] = $cost;
        }
        $install = $make('item', ['name' => 'INSTALL', 'item_name' => 'Installation', 'item_group_id' => $services, 'stock_uom_id' => $hour, 'is_stock_item' => false]);
        $selling && $make('item_price', ['item_id' => $install, 'price_list_id' => $selling, 'price_list_rate' => '25000']);

        $supplier = $make('supplier', ['name' => 'S-ROJ', 'supplier_name' => 'Roj Electronics Wholesale',
            'supplier_group_id' => DB::table('supplier_groups')->where('is_group', false)->value('id')]);
        foreach ([['WALK-IN', 'Walk-in customer', 'Individual', null], ['C-JAFF', 'Jaff Home Furnishing', 'Commercial', '07501234567'],
            ['C-NAZ', 'Naz Hotel', 'Commercial', '07701112233'], ['C-SARA', 'Sara Ahmed', 'Individual', '07509876543']] as [$code, $name, $group, $phone]) {
            $customers[$code] = $make('customer', array_filter(['name' => $code, 'customer_name' => $name, 'customer_group_id' => $customerGroup($group),
                'party_type' => $group === 'Commercial' ? 'Company' : 'Individual', 'phone' => $phone, 'is_walk_in' => $phone === null]));
        }

        Setting::put(self::KEY, array_merge(Setting::get(self::KEY, []), $made));

        return compact('items', 'costs', 'install', 'supplier', 'customers', 'brands');
    }

    /** Deletes the sample data and says how it went; returns whether some were kept because documents use them. */
    public function deleteAndTell(User $admin): bool
    {
        ['deleted' => $deleted, 'kept' => $kept] = $this->delete($admin);
        Notice::success(__('Deleted :count sample records.', ['count' => $deleted]))
            ->body($kept ? __(':count are used on documents, so they were kept. Cancel or delete those documents, then try again.', ['count' => $kept]) : null)->send();

        return $kept > 0;
    }

    /** @return array{deleted: int, kept: int} records used on a document stay (and stay listed, to try again later) */
    public function delete(User $admin): array
    {
        $kept = [];
        $deleted = 0;
        foreach (array_reverse(Setting::get(self::KEY, [])) as [$doctype, $id]) {
            $document = Document::for(DocType::named($doctype))->newQuery()->find($id);
            if (! $document) {
                continue;
            }
            try {
                $this->documents->delete($document, $admin);
                $deleted++;
            } catch (ValidationException) {
                $kept[] = [$doctype, $id];
            }
        }
        Setting::put(self::KEY, array_reverse($kept));

        return ['deleted' => $deleted, 'kept' => count($kept)];
    }
}
