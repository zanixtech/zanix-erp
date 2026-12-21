<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Selling\SellingSetup;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metadata\MetadataTestCase;

class PartyIdsTest extends MetadataTestCase
{
    public function test_a_customer_left_without_an_id_is_numbered_cust_0001_and_on(): void
    {
        $this->assertSame(['C-JAFF', 'CUST-0001', 'CUST-0002', 'CUST-0004'], [
            $this->customer('Jaff Home', 'C-JAFF'), // a typed ID stays as typed
            $this->customer('Rawa Market'),
            $this->customer('Ashti Store'),
            $this->customer('Sara Shop', 'CUST-0003') === 'CUST-0003' ? $this->customer('Dilan Market') : 'typed ID lost',
        ], 'Numbered in order; a number already typed by hand is skipped');
    }

    public function test_a_supplier_left_without_an_id_is_numbered_sup_0001_and_on(): void
    {
        $supplier = fn (string $name, ?string $id = null) => app(DocumentService::class)->create(DocType::named('supplier'), array_filter(['name' => $id, 'supplier_name' => $name,
            'supplier_group_id' => DB::table('supplier_groups')->where('supplier_group_name', 'Local')->value('id')]), $this->admin)->name;

        $this->assertSame(['SUP-0001', 'S-ALI', 'SUP-0002'], [$supplier('Rebwar Miran'), $supplier('Ali Trading', 'S-ALI'), $supplier('Erbil Foods')]);
    }

    public function test_setup_adds_the_customer_numbering_once_and_keeps_a_companys_own(): void
    {
        $customer = DB::table('doc_types')->where('name', 'customer')->value('id');
        $this->assertSame(['CUST-.####'], DB::table('naming_series')->where('doc_type_id', $customer)->pluck('pattern')->all());

        app(SellingSetup::class)->forCompany($this->company);
        $this->assertSame(1, DB::table('naming_series')->where('doc_type_id', $customer)->count(), 'Running setup again adds nothing');

        DB::table('naming_series')->where('doc_type_id', $customer)->update(['pattern' => 'C-.#####']);
        app(SellingSetup::class)->forCompany($this->company);
        $this->assertSame(['C-.#####'], DB::table('naming_series')->where('doc_type_id', $customer)->pluck('pattern')->all(), 'A numbering the company chose is kept');
        $this->assertSame('C-00001', $this->customer('Rawa Market'));
    }

    private function customer(string $name, ?string $id = null): string
    {
        return app(DocumentService::class)->create(DocType::named('customer'), array_filter(['name' => $id, 'phone' => self::uniquePhone(), 'customer_name' => $name,
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')]), $this->admin)->name;
    }
}
