<?php

namespace Tests\Feature\Frontend;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\User;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metadata\MetadataTestCase;

/** A form's lists, loaded ahead in one request so the first click shows them (Aga, 2027-01-01). */
class LinksAheadTest extends MetadataTestCase
{
    private const INVOICE = 'http://acme.zanix.test/next/d/sales_invoice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        foreach (['Azad', 'Dana'] as $name) {
            app(DocumentService::class)->create(DocType::named('customer'), ['phone' => self::uniquePhone(), 'customer_name' => $name,
                'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin);
        }
    }

    public function test_the_lists_are_the_ones_a_click_would_bring(): void
    {
        $values = ['company_id' => $this->company->id];
        $fields = ['customer_id', 'company_id', 'set_warehouse_id', 'items.item_id', 'items.income_account_id'];
        $ahead = $this->getJson(self::INVOICE.'/links?'.http_build_query(['fields' => $fields, 'values' => $values]))->assertOk()->json();

        $this->assertSame($fields, array_keys($ahead));
        $this->assertCount(2, $ahead['customer_id']['options']);
        foreach ($fields as $path) {
            [$table, $field] = str_contains($path, '.') ? explode('.', $path) : [null, $path];
            $clicked = $this->getJson(self::INVOICE."/links/{$field}?".http_build_query(array_filter(['q' => '', 'table' => $table]) + ['values' => $values]))->assertOk()->json();
            $this->assertSame($clicked, $ahead[$path]['options'], $path);
        }
    }

    public function test_a_list_is_whole_only_when_the_screen_can_search_it_alone(): void
    {
        $whole = fn () => collect($this->getJson(self::INVOICE.'/links?fields[]=company_id&fields[]=customer_id&fields[]=items.item_id')->json())->map(fn ($list) => $list['whole'])->all();
        $this->assertSame(['company_id' => true, 'customer_id' => false, 'items.item_id' => false], $whole(),
            'Customers are also found by their translated names, and items by barcode: neither shows in the list');

        $row = (array) DB::table('companies')->first();
        unset($row['id']);
        DB::table('companies')->insert(array_map(fn ($i) => ['name' => "Many {$i}", 'abbreviation' => "M{$i}"] + $row, range(1, 50)));
        $this->assertFalse($whole()['company_id'], 'More than one list holds');
    }

    public function test_only_link_fields_are_answered_and_only_to_those_who_may_open_the_form(): void
    {
        $this->assertSame([], $this->getJson(self::INVOICE.'/links?fields[]=remarks&fields[]=nothing&fields[]=nothing.item_id&fields[]=items.qty')->assertOk()->json());
        $this->assertSame([], $this->getJson('http://acme.zanix.test/next/d/product_bundle/links?fields[]=items.item_id')->assertOk()->json(), 'A list the doc type makes itself is asked on the click');

        $clerk = app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']);
        $this->flushSession();
        $this->actingAs($clerk)->getJson(self::INVOICE.'/links?fields[]=customer_id')->assertForbidden();
    }

    public function test_someone_limited_to_a_company_gets_only_theirs(): void
    {
        $other = app(DocumentService::class)->create(DocType::named('company'), ['name' => 'Second', 'abbreviation' => 'SC', 'default_currency_id' => $this->currencyId('IQD')], $this->admin);
        $role = app(RoleManager::class)->create('Seller');
        app(RoleManager::class)->setPermissions($role, [DocType::named('sales_invoice')->id => ['create']]);
        $user = app(UserManager::class)->create(['name' => 'Seller', 'email' => 'seller@acme.test', 'password' => 'secret-secret-1']);
        app(UserManager::class)->setRoles($user, [$role->id]);
        DB::table('user_restrictions')->insert(['user_id' => $user->id, 'doc_type_id' => DocType::named('company')->id, 'value_id' => $other->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->flushSession();

        $options = $this->actingAs(User::query()->findOrFail($user->id))->getJson(self::INVOICE.'/links?fields[]=company_id')->assertOk()->json('company_id.options');
        $this->assertSame([(string) $other->id], array_column($options, 'value'));
    }

    public function test_the_form_says_what_a_list_depends_on(): void
    {
        $layout = $this->get(self::INVOICE.'/new')->assertOk()->inertiaProps()['layout'];
        $fields = collect($layout)->flatMap(fn ($tab) => $tab['sections'])->flatMap(fn ($section) => array_merge(...$section['columns']))->keyBy('name');

        $this->assertSame(['company_id'], $fields['set_warehouse_id']['needs']);
        $this->assertArrayNotHasKey('needs', $fields['customer_id']);
    }
}
