<?php

namespace Tests\Feature\Inventory;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\DocumentActivity;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use App\Selling\PriceLookup;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

/** A bundle on one page (Aga, 2026-12-31): a name, the items in it, a price and a barcode; Zanix makes its item. */
class ProductBundleFormTest extends MetadataTestCase
{
    private const URL = 'http://acme.zanix.test/next/d/product_bundle';

    private DocumentService $documents;

    private int $shirt;

    private int $socks;

    private int $list;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->documents = app(DocumentService::class);
        $this->list = (int) DB::table('price_lists')->where('selling', true)->orderBy('id')->value('id');
        $this->shirt = $this->item('SHIRT', 'Shirt', '20000');
        $this->socks = $this->item('SOCKS', 'Socks', '3000');
    }

    public function test_a_name_items_and_a_price_make_a_bundle_that_can_be_sold(): void
    {
        $this->post(self::URL, ['values' => $this->form()])->assertSessionHasNoErrors()->assertRedirect();

        $bundle = $this->bundle();
        $item = DB::table('items')->find($bundle->item_id);
        $this->assertSame(['SUMMER-SET', 'Summer Set', false, true], [$item->name, $item->item_name, $item->is_stock_item, $item->is_enabled]);
        $this->assertSame((int) DB::table('items')->where('id', $this->shirt)->value('item_group_id'), (int) $item->item_group_id);
        $this->assertSame('24000.000', $this->rate($bundle));
        $this->assertSame('622001', DB::table('item_barcodes')->where('parent_id', $item->id)->value('barcode'));

        // The page shows them from the item, with what the items cost one by one.
        $this->get(self::URL.'/'.$bundle->id)->assertOk()->assertInertia(fn ($page) => $page
            ->where('values.bundle_name', 'Summer Set')->where('values.price', '24000.000')->where('values.separate_price', '26000.000')->where('values.barcode', '622001'));
    }

    public function test_the_price_is_the_items_own_in_both_places(): void
    {
        $bundle = $this->make();
        $price = Document::for(DocType::named('item_price'))->newQuery()->where('item_id', $bundle->item_id)->sole();
        $this->documents->update($price, ['price_list_rate' => '23000'], $this->admin);
        $this->get(self::URL.'/'.$bundle->id)->assertInertia(fn ($page) => $page->where('values.price', '23000.000'));

        // Saving something else leaves it; a new price changes the same record, and the change is logged.
        $this->documents->update($bundle, ['bundle_name' => 'Beach Set'], $this->admin);
        $this->assertSame('23000.000', $this->rate($bundle));
        $this->put(self::URL.'/'.$bundle->id, ['values' => ['bundle_name' => 'Beach Set', 'price' => '22000', 'barcode' => '622001', 'is_enabled' => true]])->assertSessionHasNoErrors();
        $this->assertSame('22000.000', (string) $price->refresh()->price_list_rate);
        $this->assertSame(1, DB::table('item_prices')->where('item_id', $bundle->item_id)->count());
        $log = DocumentActivity::query()->where(['doc_type_id' => DocType::named('product_bundle')->id, 'document_id' => $bundle->id])->latest('id')->first();
        $this->assertStringContainsString('22000', json_encode($log->details));

        // Emptied: the bundle has no price.
        $this->put(self::URL.'/'.$bundle->id, ['values' => ['price' => '', 'barcode' => '']])->assertSessionHasNoErrors();
        $this->assertNull($this->rate($bundle));
        $this->assertSame(0, DB::table('item_barcodes')->where('parent_id', $bundle->item_id)->count());
    }

    public function test_renaming_and_disabling_reach_the_item_and_back(): void
    {
        $bundle = $this->make();
        $this->documents->update($bundle, ['bundle_name' => 'Beach Set', 'is_enabled' => false], $this->admin);
        $item = $this->itemOf($bundle);
        $this->assertSame(['Beach Set', false], [$item->item_name, (bool) $item->is_enabled]);

        $this->documents->update($item, ['item_name' => 'Sea Set'], $this->admin);
        $this->assertSame('Sea Set', $bundle->refresh()->bundle_name);
    }

    public function test_the_form_works_out_the_separate_price_while_typing(): void
    {
        $calculate = fn (array $items) => $this->postJson(self::URL.'/calculate', ['values' => ['items' => $items]])->assertOk()->json('values.separate_price');
        $this->assertSame('26000.000', $calculate([['item_id' => $this->shirt, 'qty' => '1'], ['item_id' => $this->socks, 'qty' => '2']]));
        $free = $this->item('BAG', 'Bag', null);
        $this->assertNull($calculate([['item_id' => $this->shirt, 'qty' => '1'], ['item_id' => $free, 'qty' => '1']]), 'One has no price');
        $this->assertSame(0, DB::table('product_bundles')->count());
    }

    public function test_messages_are_on_the_bundles_own_fields_and_nothing_is_left_behind(): void
    {
        $before = DB::table('items')->count();
        $this->post(self::URL, ['values' => ['price' => '-5'] + $this->form()])->assertSessionHasErrors(['values.price' => 'The price can\'t be negative.']);
        $this->documents->update(Document::for(DocType::named('item'))->newQuery()->find($this->shirt), ['barcodes' => [['barcode' => '622001']]], $this->admin);
        $this->post(self::URL, ['values' => $this->form()])->assertSessionHasErrors('values.barcode');
        $this->post(self::URL, ['values' => ['bundle_name' => ''] + $this->form()])->assertSessionHasErrors('values.bundle_name');
        $this->assertSame([$before, 0], [DB::table('items')->count(), DB::table('product_bundles')->count()]);
    }

    public function test_two_bundles_with_one_name_get_their_own_codes(): void
    {
        $this->make(['barcode' => null]);
        $second = $this->make(['barcode' => null]);
        $this->assertSame('SUMMER-SET-2', $this->itemOf($second)->name);
        $kurdish = $this->make(['barcode' => null, 'bundle_name' => 'کۆمەڵەی هاوین']);
        $this->assertSame('کۆمەڵەی-هاوین', $this->itemOf($kurdish)->name);
    }

    public function test_an_unused_bundle_is_deleted_with_its_item_and_a_sold_one_stays(): void
    {
        $bundle = $this->make();
        $item = $bundle->item_id;
        $this->delete(self::URL.'/'.$bundle->id)->assertRedirect('/next/d/product_bundle');
        $this->assertFalse(DB::table('items')->where('id', $item)->exists());
        $this->assertFalse(DB::table('item_prices')->where('item_id', $item)->exists());
        $this->assertTrue(DB::table('items')->where('id', $this->shirt)->exists());

        $sold = $this->make();
        $customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-1', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin);
        $this->documents->create(DocType::named('quotation'), ['customer_id' => $customer->id, 'posting_date' => now()->toDateString(), 'items' => [['item_id' => $sold->item_id, 'qty' => '1']]], $this->admin);
        try {
            $this->documents->delete($sold, $this->admin);
            $this->fail('A used bundle was deleted.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Disable it instead', $e->errors()['id'][0]);
        }
        $this->assertSame((int) $sold->item_id, (int) $sold->refresh()->item_id);
        $this->get(self::URL.'/'.$sold->id)->assertInertia(fn ($page) => $page->where('steps.delete.action', 'disable'));
        $this->post(self::URL.'/'.$sold->id.'/actions/disable');
        $this->assertFalse((bool) $this->itemOf($sold)->is_enabled);
    }

    public function test_a_bundle_made_the_old_way_keeps_its_item(): void
    {
        $set = $this->item('OLD', 'Old set', '9000', ['is_stock_item' => false]);
        $bundle = $this->documents->create(DocType::named('product_bundle'), ['item_id' => $set, 'items' => [['item_id' => $this->shirt, 'qty' => '1']]], $this->admin);
        $this->assertSame(['Old set', '9000.000', false], [$bundle->bundle_name, $this->rate($bundle), (bool) $bundle->owns_item]);
        $this->documents->update($bundle, ['price' => '8000'], $this->admin);
        $this->assertSame('8000.000', $this->rate($bundle));
        $this->documents->delete($bundle, $this->admin);
        $this->assertTrue(DB::table('items')->where('id', $set)->exists());
    }

    public function test_goods_and_services_are_offered_but_no_bundles_main_items_or_serials(): void
    {
        $service = $this->item('INSTALL', 'Installation', '5000', ['is_stock_item' => false]);
        $this->item('PHONE', 'Phone', null, ['has_serial_no' => true]);
        $main = $this->item('PLAN', 'Plan', null, ['is_stock_item' => false, 'has_variants' => true]);
        $bundle = $this->make();
        $offered = fn (array $query = []) => array_column($this->getJson(self::URL.'/links/item_id?'.http_build_query(['table' => 'items'] + $query))->assertOk()->json('options'), 'value');
        $this->assertEqualsCanonicalizing([(string) $service, (string) $this->shirt, (string) $this->socks], $offered());
        $this->assertEqualsCanonicalizing([(string) $service, (string) $this->socks], $offered(['taken' => [$this->shirt]]), 'Not twice in one bundle');
        $this->assertSame([(string) $service], $offered(['q' => 'install']));

        $refused = fn (int $item) => $this->post(self::URL, ['values' => ['barcode' => '', 'items' => [['item_id' => $item, 'qty' => '1']]] + $this->form()]);
        $refused($main)->assertSessionHasErrors(['values.items.0.item_id' => 'Row 1: Plan has variants. Choose the variant that is in the bundle, e.g. its size or plan.']);
        $refused((int) $bundle->item_id)->assertSessionHasErrors(['values.items.0.item_id' => 'Row 1: Summer Set is a bundle itself. Add the items in it instead.']);

        $this->make(['barcode' => null, 'bundle_name' => 'With service', 'items' => [['item_id' => $service, 'qty' => '1']]]);
        $this->expectExceptionMessage('is inside another bundle');
        $this->documents->create(DocType::named('product_bundle'), ['item_id' => $service, 'items' => [['item_id' => $this->shirt, 'qty' => '1']]], $this->admin);
    }

    public function test_the_api_gives_the_price_and_leaves_what_isnt_mentioned(): void
    {
        $bundle = $this->make();
        $headers = ['Authorization' => 'Bearer '.$this->admin->createToken('test')->plainTextToken];
        auth()->logout();
        $this->patchJson('http://acme.zanix.test/api/v1/product_bundle/'.$bundle->id, ['bundle_name' => 'Beach Set'], $headers)->assertOk()
            ->assertJsonPath('data.price', '24000.000')->assertJsonPath('data.barcode', '622001')->assertJsonPath('data.item_id', (int) $bundle->item_id);
        $this->assertSame('24000.000', $this->rate($bundle));
    }

    public function test_a_user_without_access_to_prices_neither_sees_nor_changes_them(): void
    {
        $bundle = $this->make();
        $users = app(UserManager::class);
        $clerk = $users->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'correct-horse-battery']);
        $role = app(RoleManager::class)->create('Bundles');
        app(RoleManager::class)->setPermissions($role, [DocType::named('product_bundle')->id => ['read', 'create', 'write']]);
        $users->setRoles($clerk, [$role->id]);
        $this->actingAs($clerk);

        $this->get(self::URL.'/'.$bundle->id)->assertOk()->assertInertia(fn ($page) => $page->where('values.price', null)->where('values.separate_price', null)
            ->where('layout', fn ($layout) => ! str_contains(json_encode($layout), '"name":"price"')));
        $this->assertNull($this->postJson(self::URL.'/calculate', ['values' => ['items' => [['item_id' => $this->shirt, 'qty' => '1']]]])->json('values.separate_price'));
        $this->put(self::URL.'/'.$bundle->id, ['values' => ['bundle_name' => 'Beach Set', 'price' => '', 'barcode' => '622001', 'is_enabled' => true]])->assertSessionHasNoErrors();
        $this->assertSame(['Beach Set', '24000.000'], [$this->itemOf($bundle)->item_name, $this->rate($bundle)], 'Renamed without access to items; the price stays');
    }

    private function form(): array
    {
        return ['bundle_name' => 'Summer Set', 'price' => '24000', 'barcode' => '622001', 'is_enabled' => true,
            'items' => [['item_id' => $this->shirt, 'qty' => '1'], ['item_id' => $this->socks, 'qty' => '2']]];
    }

    private function make(array $with = []): Document
    {
        return $this->documents->create(DocType::named('product_bundle'), $with + $this->form(), $this->admin);
    }

    private function bundle(): Document
    {
        return Document::for(DocType::named('product_bundle'))->newQuery()->sole();
    }

    private function itemOf(Document $bundle): Document
    {
        return Document::for(DocType::named('item'))->newQuery()->findOrFail($bundle->item_id);
    }

    private function rate(Document $bundle): ?string
    {
        return app(PriceLookup::class)->rate((int) $bundle->item_id, $this->list, null, now()->toDateString())['rate'] ?? null;
    }

    private function item(string $code, string $name, ?string $price, array $extra = []): int
    {
        $id = $this->documents->create(DocType::named('item'), $extra + ['name' => $code, 'item_name' => $name, 'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'),
            'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
        $price && $this->documents->create(DocType::named('item_price'), ['item_id' => $id, 'price_list_id' => $this->list, 'price_list_rate' => $price], $this->admin);

        return $id;
    }
}
