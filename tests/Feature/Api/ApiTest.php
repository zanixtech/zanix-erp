<?php

namespace Tests\Feature\Api;

use App\Filament\App\Pages\Security\ApiTokensPage;
use App\Metadata\CustomFieldManager;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\NamingSeries;
use App\Models\SecurityEvent;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use Livewire\Livewire;
use Tests\Feature\Metadata\MetadataTestCase;

class ApiTest extends MetadataTestCase
{
    private string $token;

    private const API = 'http://acme.zanix.test/api/v1';

    protected function setUp(): void
    {
        parent::setUp();

        $orders = $this->createTestOrderDocType();
        NamingSeries::query()->create(['doc_type_id' => $orders->id, 'pattern' => 'ORD-.####']);
        $this->token = $this->admin->createToken('test')->plainTextToken;
        auth()->logout(); // API calls authenticate with the token only
    }

    private function api(string $method, string $path, array $data = [], array $headers = [], ?string $token = null)
    {
        return $this->json($method, self::API.$path, $data, ['Authorization' => 'Bearer '.($token ?? $this->token)] + $headers);
    }

    public function test_a_token_is_required(): void
    {
        $this->getJson(self::API.'/doctypes')->assertUnauthorized();
        $this->api('GET', '/doctypes', token: 'nonsense')->assertUnauthorized();
    }

    public function test_doc_types_and_their_fields_are_described(): void
    {
        $this->api('GET', '/doctypes')->assertOk()->assertJsonFragment(['name' => 'test_order', 'submittable' => true]);

        $this->api('GET', '/doctypes/test_order')->assertOk()
            ->assertJsonPath('data.fields.0.fieldname', 'company_id')
            ->assertJsonPath('data.tables.0.fieldname', 'items');
    }

    public function test_create_read_update_and_delete_with_lines(): void
    {
        $id = $this->api('POST', '/test_order', [
            'customer_name' => 'Jaff Home',
            'items' => [['item_name' => 'Fridge', 'qty' => '2', 'rate' => '600000']],
        ])->assertCreated()
            ->assertJsonPath('data.name', 'ORD-0001')
            ->assertJsonPath('data.amount', '1200000.000')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.items.0.item_name', 'Fridge')
            ->json('data.id');

        $this->api('GET', "/test_order/{$id}")->assertOk()->assertJsonPath('data.customer_name', 'Jaff Home');
        $this->api('PATCH', "/test_order/{$id}", ['status' => 'Paid'])->assertOk()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.items.0.qty', '2.000000000');
        $this->api('DELETE', "/test_order/{$id}")->assertNoContent();
        $this->api('GET', "/test_order/{$id}")->assertNotFound();
    }

    public function test_the_lifecycle_runs_through_the_api(): void
    {
        $id = $this->api('POST', '/test_order', ['customer_name' => 'A', 'amount' => '10'])->json('data.id');

        $this->api('POST', "/test_order/{$id}/submit")->assertOk()->assertJsonPath('data.status', 'submitted');
        $this->api('PATCH', "/test_order/{$id}", ['notes' => 'x'])->assertUnprocessable()
            ->assertJsonPath('errors.docstatus.0', 'Test Order ORD-0001 is submitted, so it can\'t be changed. To correct it, cancel it and then amend it.');
        $this->api('POST', "/test_order/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->api('POST', "/test_order/{$id}/amend")->assertCreated()->assertJsonPath('data.name', 'ORD-0001-1');
        $this->api('GET', "/test_order/{$id}/activity")->assertOk()->assertJsonPath('data.0.action', 'cancelled');
    }

    public function test_validation_errors_are_the_same_as_on_screen_and_in_the_requested_language(): void
    {
        $this->api('POST', '/test_order', ['customer_name' => '', 'items' => [['item_name' => 'X', 'qty' => 'two', 'rate' => '1']]])
            ->assertUnprocessable()
            ->assertJsonPath('errors.customer_name.0', 'Customer Name is required. Enter a value for it.')
            ->assertJson(fn ($json) => $json->where('errors', fn ($errors) => $errors['items.0.qty'][0] === 'Qty in row 1 of Items must be a number, for example 1500 or 1500.250.')->etc());

        $this->api('GET', '/nothing')->assertNotFound()->assertJsonPath('message', 'There is no document type "nothing". GET /api/v1/doctypes lists them.');
    }

    public function test_arabic_digits_in_json_are_normalised(): void
    {
        $this->api('POST', '/test_order', ['customer_name' => 'A', 'amount' => '١٢٥٠٫٥'])->assertUnprocessable(); // ٫ isn't a decimal point
        $this->api('POST', '/test_order', ['customer_name' => 'A', 'amount' => '١٢٥٠'])->assertCreated()->assertJsonPath('data.amount', '1250.000');
    }

    public function test_lists_filter_search_sort_and_paginate_on_indexed_fields_only(): void
    {
        $service = app(DocumentService::class);
        foreach (['Paid' => 'Jaff Home', 'Draft' => 'Rozh Market', 'Cancelled' => 'Jaff Shop'] as $status => $customer) {
            $service->create(DocType::named('test_order'), ['customer_name' => $customer, 'amount' => '1', 'status' => $status]);
        }

        $this->api('GET', '/test_order?filter[status]=Paid')->assertOk()->assertJsonCount(1, 'data');
        $this->api('GET', '/test_order?filter[status][in]=Paid,Draft')->assertJsonCount(2, 'data');
        $this->api('GET', '/test_order?search=jaff&sort=customer_name')->assertJsonPath('data.0.customer_name', 'Jaff Home')->assertJsonCount(2, 'data');
        $this->api('GET', '/test_order?per_page=2')->assertJsonPath('meta.total', 3)->assertJsonPath('meta.last_page', 2);
        $this->api('GET', '/test_order?filter[notes]=x')->assertUnprocessable()->assertJsonPath('errors.filter.0', fn ($m) => str_contains($m, 'has no index'));
        $this->api('GET', '/test_order?filter[status][like]=x')->assertUnprocessable();
    }

    public function test_tokens_carry_the_users_permissions_and_restrictions(): void
    {
        $clerk = app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']);
        $token = $clerk->createToken('t')->plainTextToken;

        $this->api('GET', '/test_order', token: $token)->assertForbidden()
            ->assertJsonPath('message', 'You don\'t have permission to see Test Order. Ask an administrator to give one of your roles the "See" permission for Test Order.');
        $this->assertNotContains('test_order', collect($this->api('GET', '/doctypes', token: $token)->json('data'))->pluck('name'));

        $role = app(RoleManager::class)->create('Reader');
        app(RoleManager::class)->setPermissions($role, [DocType::named('test_order')->id => ['read']]);
        app(UserManager::class)->setRoles($clerk, [$role->id]);
        $this->api('GET', '/test_order', token: $token)->assertOk();
        $this->api('POST', '/test_order', ['customer_name' => 'A', 'amount' => '1'], token: $token)->assertForbidden();
    }

    public function test_custom_fields_appear_in_the_api_and_its_description(): void
    {
        app(CustomFieldManager::class)->add(DocType::named('test_order'), ['label' => 'Delivery phone', 'fieldtype' => 'phone']);

        $this->api('POST', '/test_order', ['customer_name' => 'A', 'amount' => '1', 'custom_delivery_phone' => '0750'])
            ->assertCreated()->assertJsonPath('data.custom_delivery_phone', '0750');

        $this->actingAs($this->admin, 'web'); // the API call above switched the default guard to sanctum
        $this->getJson('http://acme.zanix.test/api-docs/openapi.json')->assertOk()
            ->assertJsonPath('openapi', '3.1.0')
            ->assertJsonPath('components.schemas.TestOrder.properties.custom_delivery_phone.x-custom-field', true)
            ->assertJsonPath('components.schemas.TestOrder.properties.amount.format', 'decimal');
    }

    public function test_pdfs_come_from_the_api_in_any_language(): void
    {
        $id = $this->api('POST', '/test_order', ['customer_name' => 'A', 'amount' => '1'])->json('data.id');

        $pdf = $this->get(self::API."/test_order/{$id}/pdf?lang=ar", ['Authorization' => 'Bearer '.$this->token]);
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_the_session_cannot_be_used_for_the_api(): void
    {
        $this->actingAs($this->admin)->getJson(self::API.'/doctypes')->assertUnauthorized();
    }

    public function test_users_create_and_revoke_tokens_and_both_are_logged(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(ApiTokensPage::class)
            ->callAction('create', ['name' => 'Online shop', 'expires' => '30'])
            ->assertSee('shown only once');

        $token = $this->admin->tokens()->where('name', 'Online shop')->sole();
        $this->assertTrue($token->expires_at->isSameDay(now()->addDays(30)));

        Livewire::test(ApiTokensPage::class)->callTableAction('revoke', $token);
        $this->assertFalse($this->admin->tokens()->where('name', 'Online shop')->exists());
        $this->assertSame(['api.token_created', 'api.token_revoked'], SecurityEvent::query()->where('event', 'like', 'api.%')->orderBy('id')->pluck('event')->all());
    }
}
