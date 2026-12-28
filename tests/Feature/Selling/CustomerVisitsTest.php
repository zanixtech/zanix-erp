<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use App\Selling\Visits;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

/** Customer visits from the field app (Hunar, 2026-12-28). */
class CustomerVisitsTest extends MetadataTestCase
{
    private const SHOP = [36.191000, 44.009000];

    private DocumentService $documents;

    private User $rep;

    private int $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->documents = app(DocumentService::class);
        $roles = app(RoleManager::class);
        $role = $roles->create('Field Rep');
        $roles->setPermissions($role, [
            DocType::named('customer_visit')->id => ['read', 'create', 'write'],
            DocType::named('customer')->id => ['read'],
            DocType::named('sales_invoice')->id => ['read', 'create', 'write', 'submit'],
            DocType::named('item')->id => ['read'],
        ]);
        $this->rep = app(UserManager::class)->create(['name' => 'Rep Ali', 'email' => 'rep@acme.test', 'password' => 'secret-secret-1']);
        $this->rep->roles()->attach($role);
        $this->customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-1', 'customer_name' => 'Newroz Shop', 'phone' => self::uniquePhone(),
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
    }

    public function test_the_first_check_in_saves_the_customers_location_and_check_out_records_what_came_of_it(): void
    {
        $visit = $this->checkIn(self::SHOP);
        $this->assertSame('Rep Ali', $visit->rep);
        $this->assertSame((int) $this->rep->id, (int) $visit->rep_id);
        $this->assertNotNull($visit->checkin_at);
        $this->assertTrue((bool) $visit->saved_location);
        $this->assertSame(['36.191000', '44.009000'], array_values((array) DB::table('customers')->where('id', $this->customer)->first(['latitude', 'longitude'])));

        $this->assertErrors(fn () => $this->checkIn(self::SHOP), 'customer_id', 'You are still checked in at Newroz Shop');

        $url = "http://acme.zanix.test/next/d/customer_visit/{$visit->id}/actions/checkOut";
        $r = $this->actingAs($this->rep)->post($url, ['data' => ['outcome' => 'No Order']]);
        $r->assertSessionHasErrors(['data.reason' => 'Say why there was no order.']);
        $this->actingAs($this->rep)->post($url, ['data' => ['outcome' => 'No Order', 'reason' => 'Closed for lunch']])->assertSessionHasNoErrors();
        $visit->refresh();
        $this->assertNotNull($visit->checkout_at);
        $this->assertSame(['No Order', 'Closed for lunch'], [$visit->outcome, $visit->reason]);

        $this->documents->update($visit, ['checkin_lat' => '1', 'checkin_lng' => '1', 'rep' => 'Someone else', 'reason' => 'Shop closed for lunch'], $this->admin);
        $this->assertSame([36.191, 44.009, 'Rep Ali', 'Shop closed for lunch'], [(float) $visit->refresh()->checkin_lat, (float) $visit->checkin_lng, $visit->rep, $visit->reason],
            'Where and who checked in never changes; the reason can');
    }

    public function test_a_check_in_too_far_is_refused_and_a_failed_visit_is_kept_with_its_reason(): void
    {
        DB::table('customers')->where('id', $this->customer)->update(['latitude' => self::SHOP[0], 'longitude' => self::SHOP[1]]);
        $far = [self::SHOP[0] + 0.0018, self::SHOP[1]]; // about 200 m north
        $this->assertEqualsWithDelta(200, Visits::metres(...self::SHOP, ...$far), 1);

        $this->assertErrors(fn () => $this->checkIn($far), 'distance', 'You are 200 m from Newroz Shop\'s saved location; you must be within 50 m to check in.');
        $this->assertErrors(fn () => $this->checkIn([null, null]), 'checkin_lat', 'Turn on location for the app');

        $this->assertErrors(fn () => $this->checkIn($far, ['is_failed' => true]), 'reason', 'Say why you couldn\'t check in');
        $failed = $this->checkIn($far, ['is_failed' => true, 'reason' => 'The saved location is across the street']);
        $this->assertTrue((bool) $failed->is_failed);
        $this->assertNotNull($failed->checkout_at, 'A failed visit is closed at once');
        $this->assertSame('No Order', $failed->outcome);
        $this->assertSame((string) self::SHOP[0], rtrim(rtrim((string) DB::table('customers')->where('id', $this->customer)->value('latitude'), '0'), '.'), 'A failed visit never moves the location');

        DB::table('companies')->where('id', $this->company->id)->update(['visit_distance' => 300]);
        $visit = $this->checkIn($far);
        $this->assertEqualsWithDelta(200, (float) $visit->distance, 1);
        $this->assertFalse((bool) $visit->saved_location);
    }

    public function test_with_check_in_before_selling_on_a_rep_sells_only_while_checked_in(): void
    {
        DB::table('companies')->where('id', $this->company->id)->update(['visit_required' => true]);
        $item = $this->documents->create(DocType::named('item'), ['name' => 'SVC', 'item_name' => 'Delivery service', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Services')->value('id') ?? DB::table('item_groups')->value('id'),
            'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
        $sale = fn (User $by) => $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $this->customer, 'company_id' => $this->company->id,
            'items' => [['item_id' => $item, 'qty' => '1', 'rate' => '5000']]], $by), $by);

        $this->actingAs($this->rep);
        $this->assertErrors(fn () => $sale($this->rep), 'customer_id', 'Check in at Newroz Shop first');

        $this->actingAs($this->admin);
        $this->assertSame(1, $sale($this->admin)->docstatus->value, 'The office isn\'t held up');

        $this->checkIn(self::SHOP);
        $this->actingAs($this->rep);
        $this->assertSame(1, $sale($this->rep)->docstatus->value, 'Checked in, the rep sells');

        DB::table('companies')->where('id', $this->company->id)->update(['visit_required' => false]);
        DB::table('customer_visits')->update(['checkout_at' => now(), 'outcome' => 'Order Placed']);
        $this->assertSame(1, $sale($this->rep)->docstatus->value, 'With the setting off, no check-in is needed');
    }

    /** @param  array{0: ?float, 1: ?float}  $at */
    private function checkIn(array $at, array $extra = []): Document
    {
        $this->actingAs($this->rep);
        try {
            return $this->documents->create(DocType::named('customer_visit'), $extra + ['customer_id' => $this->customer, 'checkin_lat' => $at[0], 'checkin_lng' => $at[1]], $this->rep)->refresh();
        } finally {
            $this->actingAs($this->admin);
        }
    }

    private function assertErrors(callable $fn, string $field, string $contains): void
    {
        try {
            $fn();
            $this->fail("Expected an error on {$field}");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors(), json_encode($e->errors()));
            $this->assertStringContainsString($contains, $e->errors()[$field][0]);
        }
    }
}
