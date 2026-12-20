<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Support\Phones;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class CustomerPhoneTest extends MetadataTestCase
{
    private const API = 'http://acme.zanix.test/api/v1';

    public function test_the_same_number_written_differently_is_one_number(): void
    {
        foreach (['0750 123 4567', '+964 750 123 4567', '00964 7501234567', '964-750-123-4567', '(0750) 123-4567', '٠٧٥٠١٢٣٤٥٦٧', '۰۷۵۰۱۲۳۴۵۶۷'] as $written) {
            $this->assertSame('7501234567', Phones::key($written), $written);
        }
        $this->assertNull(Phones::key(' - '));
        $this->assertNull(Phones::key(null));
        $this->assertSame('7501234567', DB::selectOne('select '.Phones::sqlKey('?').' as k', ['+964 (750) 123-4567'])->k, 'PostgreSQL agrees');
    }

    public function test_a_new_customer_needs_a_phone(): void
    {
        $this->assertSame(['phone'], array_keys($this->refused(fn () => $this->customer('Rawa Market', null))));
        $this->assertSame(['phone'], array_keys($this->refused(fn () => $this->customer('Rawa Market', ' - '))));
        $this->assertSame('0750 123 4567', $this->customer('Rawa Market', '0750 123 4567')->phone);
    }

    public function test_no_two_customers_share_a_number_however_it_is_written(): void
    {
        $rawa = $this->customer('Rawa Market', '0750 123 4567');

        $errors = $this->refused(fn () => $this->customer('Rawa Market 2', '+964 750 123 4567'));
        $this->assertStringContainsString("is already the phone of Rawa Market ({$rawa->name})", $errors['phone'][0]);
        $this->assertSame(1, DB::table('customers')->count(), 'Nothing was saved');

        // Its own number again is fine; another's is not.
        $this->documents()->update($rawa, ['phone' => '07501234567', 'customer_name' => 'Rawa Market Erbil'], $this->admin);
        $ashti = $this->customer('Ashti Store', '0770 000 1111');
        $this->assertArrayHasKey('phone', $this->refused(fn () => $this->documents()->update($ashti, ['phone' => '00964 750 123 4567'], $this->admin)));
        $this->assertSame('0770 000 1111', DB::table('customers')->where('id', $ashti->id)->value('phone'));
    }

    public function test_an_old_customer_without_a_phone_gets_one_the_next_time_it_is_saved(): void
    {
        // Brought over before the rule, with no phone and with a shared one.
        $old = $this->customer('Old Shop', '0751 999 0000');
        $twin = $this->customer('Twin Shop', '0751 999 0001');
        DB::table('customers')->where('id', $old->id)->update(['phone' => null]);
        DB::table('customers')->where('id', $twin->id)->update(['phone' => '0751 999 0002']);
        $this->customer('Third Shop', '0751 999 0003');
        DB::table('customers')->where('customer_name', 'Third Shop')->update(['phone' => '0751 999 0002']);

        $old = Document::for(DocType::named('customer'))->findOrFail($old->id);
        $this->assertArrayHasKey('phone', $this->refused(fn () => $this->documents()->update($old, ['customer_name' => 'Old Shop Erbil'], $this->admin)));
        $this->documents()->update($old, ['customer_name' => 'Old Shop Erbil', 'phone' => '0751 999 0000'], $this->admin);
        $this->assertSame('Old Shop Erbil', DB::table('customers')->where('id', $old->id)->value('customer_name'));

        $twin = Document::for(DocType::named('customer'))->findOrFail($twin->id);
        $this->assertArrayHasKey('phone', $this->refused(fn () => $this->documents()->update($twin, ['customer_name' => 'Twin Shop 2'], $this->admin)), 'Sharing a number is refused too');
    }

    public function test_only_the_walk_in_customer_goes_without_a_phone(): void
    {
        $walkIn = $this->documents()->create(DocType::named('customer'), [
            'customer_name' => 'Walk-in', 'customer_group_id' => $this->group(), 'is_walk_in' => true,
        ], $this->admin);
        $this->assertNull($walkIn->phone);
        $this->documents()->update($walkIn, ['customer_name' => 'Walk-in customer'], $this->admin);

        $errors = $this->refused(fn () => $this->documents()->update($walkIn, ['is_walk_in' => false], $this->admin));
        $this->assertStringContainsString('Walk-in (no phone)', $errors['phone'][0]);
    }

    public function test_the_api_says_why(): void
    {
        $this->customer('Rawa Market', '0750 123 4567');
        $token = $this->admin->createToken('test')->plainTextToken;
        auth()->logout(); // the API signs in with the token only

        $response = $this->json('POST', self::API.'/customer', [
            'customer_name' => 'Rawa Again', 'customer_group_id' => $this->group(), 'phone' => '+9647501234567',
        ], ['Authorization' => 'Bearer '.$token]);

        $response->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->assertStringContainsString('Each customer needs their own number', $response->json('errors.phone.0'));
    }

    private function customer(string $name, ?string $phone): Document
    {
        return $this->documents()->create(DocType::named('customer'), array_filter([
            'customer_name' => $name, 'customer_group_id' => $this->group(), 'phone' => $phone,
        ], fn ($v) => $v !== null), $this->admin);
    }

    private function group(): int
    {
        return (int) DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id');
    }

    private function documents(): DocumentService
    {
        return app(DocumentService::class);
    }

    /** @return array<string, list<string>> */
    private function refused(callable $save): array
    {
        try {
            $save();
        } catch (ValidationException $e) {
            return $e->errors();
        }
        $this->fail('Zanix saved it.');
    }
}
