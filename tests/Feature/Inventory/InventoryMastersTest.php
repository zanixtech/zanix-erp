<?php

namespace Tests\Feature\Inventory;

use App\Filament\App\Pages\Documents\CreateDocument;
use App\Filament\App\Pages\Documents\EditDocument;
use App\Metadata\DataTranslations;
use App\Metadata\DocumentService;
use App\Metadata\LinkOptions;
use App\Models\DocType;
use App\Models\Document;
use App\Models\NamingSeries;
use App\Printing\PrintContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Feature\Metadata\MetadataTestCase;

class InventoryMastersTest extends MetadataTestCase
{
    private DocumentService $documents;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
    }

    public function test_a_company_starts_with_units_item_groups_and_warehouses(): void
    {
        $this->assertTrue((bool) DB::table('uoms')->where('uom_name', 'Piece')->value('must_be_whole_number'));
        $this->assertFalse((bool) DB::table('uoms')->where('uom_name', 'Kg')->value('must_be_whole_number'));
        $this->assertSame(['Products', 'Services', 'Raw Materials'], DB::table('item_groups')->whereNotNull('parent_item_group_id')->orderBy('id')->pluck('item_group_name')->all());

        $abbr = $this->company->abbreviation;
        $warehouses = DB::table('warehouses')->where('company_id', $this->company->id)->orderBy('id')->get()->keyBy('warehouse_name');
        $this->assertTrue((bool) $warehouses["All Warehouses - {$abbr}"]->is_group);
        $this->assertFalse((bool) $warehouses["Main Store - {$abbr}"]->is_transit);
        $this->assertTrue((bool) $warehouses["Goods In Transit - {$abbr}"]->is_transit);
        $this->assertSame('FIFO', $this->company->refresh()->stock_valuation_method);

        $second = $this->documents->create(DocType::named('company'), ['name' => 'Branch Co', 'abbreviation' => 'BC', 'default_currency_id' => $this->company->default_currency_id], $this->admin);
        $this->assertSame(3, DB::table('warehouses')->where('company_id', $second->id)->count(), 'Each company gets its own warehouses');
        $this->assertSame(11, DB::table('uoms')->count(), 'Units are shared, not repeated');
    }

    public function test_the_item_code_is_typed_or_numbered_and_separate_from_the_name(): void
    {
        $item = $this->item(['name' => 'TV-55-SAM', 'item_name' => 'Samsung TV 55"']);
        $this->assertSame('TV-55-SAM', $item->name);
        $this->assertSame('Samsung TV 55"', $item->item_name);

        try {
            $this->item(['item_name' => 'No code']);
            $this->fail('An item needs a code');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('name', $e->errors());
        }

        NamingSeries::query()->create(['doc_type_id' => DocType::named('item')->id, 'pattern' => 'ITEM-.#####', 'is_default' => true]);
        $this->assertSame('ITEM-00001', $this->item(['item_name' => 'Numbered'])->name);
    }

    public function test_barcodes_are_separate_unique_and_find_the_item(): void
    {
        $tv = $this->item(['name' => 'TV-1', 'item_name' => 'Television', 'barcodes' => [['barcode' => '8806090000001', 'barcode_type' => 'EAN'], ['barcode' => 'TV1-BOX']]]);

        try {
            $this->item(['name' => 'TV-2', 'item_name' => 'Other TV', 'barcodes' => [['barcode' => 'X'], ['barcode' => 'X'], ['barcode' => 'TV1-BOX']]]);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame('Row 2: this barcode is already in row 1.', $e->errors()['barcodes.1.barcode'][0]);
            $this->assertSame('Row 3: barcode TV1-BOX belongs to item TV-1 (Television). Each barcode is for one item.', $e->errors()['barcodes.2.barcode'][0]);
        }

        $this->assertSame([$tv->id], array_keys(app(LinkOptions::class)->search('item', '8806090000001')), 'Scanning the barcode finds the item');
        $this->assertSame([$tv->id], array_keys(app(LinkOptions::class)->search('item', 'tv1-box')));
        $this->assertSame([], app(LinkOptions::class)->search('item', '880609'), 'Barcodes match exactly, not in part');
    }

    public function test_other_units_convert_to_the_stock_unit(): void
    {
        $carton = DB::table('uoms')->where('uom_name', 'Carton')->value('id');
        $item = $this->item(['name' => 'WATER', 'item_name' => 'Water bottle', 'uoms' => [['uom_id' => $carton, 'conversion_factor' => '24']]]);
        $this->assertSame('24.000000000', (string) $this->documents->rows($item, 'uoms')->first()->conversion_factor);

        try {
            $this->item(['name' => 'BAD', 'item_name' => 'Bad', 'uoms' => [['uom_id' => $this->piece(), 'conversion_factor' => '1'], ['uom_id' => $carton, 'conversion_factor' => '0']]]);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame('Row 1: this is the stock unit already; its factor is always 1.', $e->errors()['uoms.0.uom_id'][0]);
            $this->assertSame('Row 2: the conversion factor must be more than 0.', $e->errors()['uoms.1.conversion_factor'][0]);
        }
    }

    public function test_an_items_name_in_other_languages_is_searched_shown_and_printed(): void
    {
        $item = $this->item(['name' => 'FRIDGE', 'item_name' => 'Fridge', '_translations' => ['item_name' => ['ar' => 'ثلاجة', 'ckb' => 'سەلاجە', 'en' => '']]]);

        $this->assertSame(['ar' => 'ثلاجة', 'ckb' => 'سەلاجە'], app(DataTranslations::class)->for(DocType::named('item'), $item->id)['item_name']);
        $this->assertSame([$item->id], array_keys(app(LinkOptions::class)->search('item', 'ثلاج')), 'The Arabic name finds it');

        app()->setLocale('ar');
        $this->assertSame('FRIDGE: ثلاجة', app(LinkOptions::class)->label('item', $item->id));
        app()->setLocale('en');
        $this->assertSame('FRIDGE: Fridge', app(LinkOptions::class)->label('item', $item->id));

        $this->assertSame('سەلاجە', app(PrintContext::class)->build($item, 'ckb')['doc']['item_name']);

        $this->documents->update($item, ['_translations' => ['item_name' => ['ar' => '']]], $this->admin);
        $this->assertSame(['ckb' => 'سەلاجە'], app(DataTranslations::class)->for(DocType::named('item'), $item->id)['item_name'], 'Emptying a language removes it');
    }

    public function test_translations_are_entered_from_the_form(): void
    {
        Livewire::test(CreateDocument::class, ['doctype' => 'item'])
            ->fillForm(['name' => 'FAN', 'item_name' => 'Fan', 'item_group_id' => $this->group(), 'stock_uom_id' => $this->piece()])
            ->callFormComponentAction('item_name', 'translate_item_name', ['ar' => 'مروحة'])
            ->call('create')
            ->assertHasNoFormErrors();

        $item = DocType::named('item')->newDocumentQuery()->where('name', 'FAN')->sole();
        $this->assertSame('مروحة', app(DataTranslations::class)->for(DocType::named('item'), $item->id)['item_name']['ar']);

        Livewire::test(EditDocument::class, ['doctype' => 'item', 'id' => $item->id])
            ->assertFormSet(['_translations' => ['item_name' => ['ar' => 'مروحة']]]);
    }

    public function test_warehouse_and_item_group_trees_stay_sound(): void
    {
        $abbr = $this->company->abbreviation;
        $main = DB::table('warehouses')->where('warehouse_name', "Main Store - {$abbr}")->value('id');
        $warehouses = DocType::named('warehouse');

        $this->assertRefused(fn () => $this->documents->create($warehouses, ['warehouse_name' => 'Shop', 'company_id' => $this->company->id, 'parent_warehouse_id' => $main], $this->admin),
            'parent_warehouse_id', 'The parent must be a group warehouse of the same company.');
        $this->assertRefused(fn () => $this->documents->create($warehouses, ['warehouse_name' => 'main store - '.strtolower($abbr), 'company_id' => $this->company->id], $this->admin),
            'warehouse_name', 'This company already has a warehouse called "main store - '.strtolower($abbr).'". Use another name.');
        $this->assertRefused(fn () => $this->documents->create($warehouses, ['warehouse_name' => 'Road', 'company_id' => $this->company->id, 'is_group' => true, 'is_transit' => true], $this->admin),
            'is_transit', 'An in-transit warehouse holds goods, so it can\'t be a group.');

        $groups = DocType::named('item_group');
        $root = DB::table('item_groups')->whereNull('parent_item_group_id')->value('id');
        $phones = $this->documents->create($groups, ['item_group_name' => 'Phones', 'parent_item_group_id' => $root, 'is_group' => true], $this->admin);
        $this->assertRefused(fn () => $this->documents->update($groups->newDocumentQuery()->find($root), ['parent_item_group_id' => $phones->id], $this->admin),
            'parent_item_group_id', 'This would put the item group inside itself. Choose a parent outside it.');
        $this->assertRefused(fn () => $this->documents->update($groups->newDocumentQuery()->find($root), ['is_group' => false], $this->admin),
            'is_group', 'This item group still holds others, so it must stay a group. Move them first.');
    }

    private function item(array $data): Document
    {
        return $this->documents->create(DocType::named('item'), $data + ['item_group_id' => $this->group(), 'stock_uom_id' => $this->piece()], $this->admin);
    }

    private function group(): int
    {
        return (int) DB::table('item_groups')->where('item_group_name', 'Products')->value('id');
    }

    private function piece(): int
    {
        return (int) DB::table('uoms')->where('uom_name', 'Piece')->value('id');
    }

    private function assertRefused(callable $call, string $key, string $message): void
    {
        try {
            $call();
            $this->fail("Expected a refusal on {$key}");
        } catch (ValidationException $e) {
            $this->assertSame($message, $e->errors()[$key][0] ?? json_encode($e->errors()));
        }
    }
}
