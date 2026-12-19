<?php

namespace Tests\Feature\Api;

use App\Auth\TwoFactor;
use App\Forms\Input;
use App\Metadata\DocStatus;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentService;
use App\Metadata\LinkOptions;
use App\Models\DocType;
use App\Models\Document;
use App\Models\NamingSeries;
use App\Models\User;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use App\Security\SecuritySettings;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Metadata\MetadataTestCase;
use Tests\Feature\Metadata\TestOrderController;

/**
 * The API pieces an app such as Zanix Field needs beyond documents: signing
 * in, who am I, a document's buttons, live totals and reports.
 */
class AppApiTest extends MetadataTestCase
{
    private const API = 'http://acme.zanix.test/api/v1';

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();

        $orders = $this->createTestOrderDocType();
        NamingSeries::query()->create(['doc_type_id' => $orders->id, 'pattern' => 'ORD-.####']);
        TestOrderController::$actions = [];

        $this->clerk = app(UserManager::class)->create(['name' => 'Rebwar', 'email' => 'rebwar@acme.test', 'password' => 'van-sales-2026']);
        $role = app(RoleManager::class)->create('Van sales');
        app(RoleManager::class)->setPermissions($role, [$orders->id => ['read', 'create', 'write', 'submit']]);
        app(UserManager::class)->setRoles($this->clerk, [$role->id]);
        auth()->logout(); // the app authenticates with its token only
    }

    protected function tearDown(): void
    {
        TestOrderController::$actions = [];
        parent::tearDown();
    }

    private function signIn(array $data)
    {
        return $this->postJson(self::API.'/auth/token', $data);
    }

    private function api(string $method, string $path, string $token, array $data = [])
    {
        return $this->json($method, self::API.$path, $data, ['Authorization' => 'Bearer '.$token]);
    }

    public function test_an_app_signs_in_with_email_and_password_and_gets_a_token_and_who_it_is(): void
    {
        $response = $this->signIn(['email' => 'Rebwar@acme.test ', 'password' => 'van-sales-2026', 'device_name' => 'Rebwar\'s phone'])
            ->assertCreated()
            ->assertJsonPath('me.name', 'Rebwar')
            ->assertJsonPath('me.is_admin', false)
            ->assertJsonPath('me.roles.0.name', 'Van sales')
            ->assertJsonPath('me.company.id', $this->company->id)
            ->assertJsonPath('me.permissions.test_order', ['read', 'create', 'write', 'submit'])
            ->assertJsonPath('me.restrictions.warehouse', null);
        $token = $response->json('token');
        $this->assertNotEmpty($response->json('expires_at'));
        $this->assertSame('Rebwar\'s phone', $this->clerk->tokens()->sole()->name);
        $this->assertEqualsWithDelta(now()->addDays(90)->timestamp, $this->clerk->tokens()->sole()->expires_at->timestamp, 5);

        $this->api('GET', '/me', $token)->assertOk()->assertJsonPath('data.email', 'rebwar@acme.test');
        $this->api('GET', '/test_order', $token)->assertOk();

        // Signing out: this token stops working.
        $this->api('DELETE', '/auth/token', $token)->assertOk();
        $this->assertSame(0, $this->clerk->tokens()->count());
        $this->app['auth']->forgetGuards();
        $this->api('GET', '/me', $token)->assertUnauthorized();
    }

    public function test_wrong_passwords_count_towards_the_lockout_and_turned_off_people_cant_sign_in(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->signIn(['email' => 'rebwar@acme.test', 'password' => 'wrong'])->assertJsonValidationErrors(['email' => 'Wrong email or password']);
        }
        $this->signIn(['email' => 'rebwar@acme.test', 'password' => 'van-sales-2026'])->assertJsonValidationErrors(['email' => 'locked']);
        $this->assertSame(0, $this->clerk->tokens()->count());

        $this->admin->forceFill(['password' => 'admin-pass-2026', 'is_active' => false])->save();
        $this->signIn(['email' => $this->admin->email, 'password' => 'admin-pass-2026'])->assertJsonValidationErrors(['email' => 'Wrong email or password']);
        $this->assertSame(0, $this->admin->tokens()->count());
    }

    public function test_a_token_stops_working_when_its_person_is_turned_off(): void
    {
        $token = $this->signIn(['email' => 'rebwar@acme.test', 'password' => 'van-sales-2026'])->assertCreated()->json('token');
        $this->api('GET', '/me', $token)->assertOk();

        $this->clerk->forceFill(['is_active' => false])->save();
        $this->app['auth']->forgetGuards();

        $this->api('GET', '/me', $token)->assertUnauthorized();
    }

    public function test_with_an_authenticator_app_the_code_is_needed_and_a_wrong_one_counts_as_a_wrong_try(): void
    {
        $google2fa = new Google2FA;
        $secret = $google2fa->generateSecretKey(16);
        $recovery = app(TwoFactor::class)->enable($this->clerk, $secret);
        $credentials = ['email' => 'rebwar@acme.test', 'password' => 'van-sales-2026'];

        $this->signIn($credentials)->assertJsonValidationErrors(['code' => 'authenticator app']);
        $this->signIn($credentials + ['code' => $google2fa->getCurrentOtp($secret)])->assertCreated()->assertJsonPath('me.two_factor', true);
        $this->signIn($credentials + ['recovery_code' => $recovery[0]])->assertCreated();
        $this->signIn($credentials + ['recovery_code' => $recovery[0]])->assertJsonValidationErrors(['recovery_code' => 'Each recovery code works once']);

        // The reused recovery code and a wrong code are wrong tries: three wrong passwords more lock the account.
        $this->signIn($credentials + ['code' => '000000'])->assertJsonValidationErrors(['code' => 'That code didn\'t work']);
        for ($i = 0; $i < 3; $i++) {
            $this->signIn(['email' => 'rebwar@acme.test', 'password' => 'wrong'])->assertJsonValidationErrors(['email' => 'Wrong email or password']);
        }
        $this->signIn($credentials + ['code' => $google2fa->getCurrentOtp($secret)])->assertJsonValidationErrors(['email' => 'locked']);
    }

    public function test_when_the_company_requires_an_authenticator_app_the_app_cant_get_round_it(): void
    {
        (new SecuritySettings(twoFactorForAdmins: true))->save();
        $this->admin->forceFill(['password' => 'admin-pass-2026'])->save();

        $this->signIn(['email' => $this->admin->email, 'password' => 'admin-pass-2026'])
            ->assertJsonValidationErrors(['email' => 'Sign in on the web once to set it up']);
        $this->assertSame(0, $this->admin->tokens()->count());
    }

    public function test_me_lists_the_warehouses_a_person_is_limited_to(): void
    {
        $warehouse = DB::table('warehouses')->orderBy('id')->first();
        app(UserManager::class)->setRestrictions($this->clerk, DocType::named('warehouse'), [$warehouse->id]);
        $token = $this->clerk->createToken('test')->plainTextToken;

        $this->api('GET', '/me', $token)->assertOk()
            ->assertJsonPath('data.restrictions.warehouse.0.id', $warehouse->id)
            ->assertJsonPath('data.restrictions.warehouse.0.name', app(LinkOptions::class)->label('warehouse', $warehouse->id))
            ->assertJsonPath('data.restrictions.company', null);
    }

    public function test_live_totals_are_worked_out_without_saving(): void
    {
        $token = $this->clerk->createToken('test')->plainTextToken;

        $this->api('POST', '/test_order/calculate', $token, [
            'customer_name' => 'Jaff Home',
            'items' => [['item_name' => 'Fridge', 'qty' => '2', 'rate' => '600000'], ['item_name' => 'Fan', 'qty' => '3', 'rate' => '25000']],
        ])->assertOk()
            ->assertJsonPath('data.values.items.0.amount', '1200000.000')
            ->assertJsonPath('data.values.items.1.amount', '75000.000');

        $this->assertSame(0, Document::for(DocType::named('test_order'))->newQuery()->count());
    }

    public function test_a_documents_buttons_are_listed_and_pressed_with_their_answers(): void
    {
        TestOrderController::$actions = [new DocumentAction(
            name: 'addNote',
            label: 'Add note',
            icon: 'heroicon-o-pencil',
            handler: function (Document $document, User $user, array $data) {
                $document->forceFill(['customer_name' => $document->customer_name.' ('.$data['note'].')'])->save();

                return $document;
            },
            form: [Input::text('note', 'Note')->required()],
            visible: fn (Document $document, User $user) => $document->docstatus === DocStatus::Draft,
            success: 'Note added.',
        )];
        $token = $this->clerk->createToken('test')->plainTextToken;
        $order = app(DocumentService::class)->create(DocType::named('test_order'), ['customer_name' => 'Jaff Home', 'items' => [['item_name' => 'Fan', 'qty' => '1', 'rate' => '25000']]], $this->clerk);

        $this->api('GET', "/test_order/{$order->id}/actions", $token)->assertOk()
            ->assertJsonPath('data.0.name', 'addNote')
            ->assertJsonPath('data.0.fields.0.name', 'note')
            ->assertJsonPath('data.0.fields.0.required', true);

        $this->api('POST', "/test_order/{$order->id}/actions/addNote", $token, ['data' => []])
            ->assertJsonValidationErrors(['data.note' => 'Note is required']);

        $this->api('POST', "/test_order/{$order->id}/actions/addNote", $token, ['data' => ['note' => 'call first']])->assertOk()
            ->assertJsonPath('message', 'Note added.')
            ->assertJsonPath('doctype', 'test_order')
            ->assertJsonPath('data.customer_name', 'Jaff Home (call first)');

        $this->api('POST', "/test_order/{$order->id}/actions/nothing", $token)->assertNotFound();
    }

    public function test_reports_are_listed_and_run_with_their_filters(): void
    {
        $token = $this->admin->createToken('test')->plainTextToken;

        $list = $this->api('GET', '/reports', $token)->assertOk()->json('data');
        $this->assertContains('stock-balance', array_column($list, 'key'));

        $this->api('GET', '/reports/stock-balance?company_id='.$this->company->id, $token)->assertOk()
            ->assertJsonPath('data.key', 'stock-balance')
            ->assertJsonPath('data.filters.company_id', (string) $this->company->id)
            ->assertJsonStructure(['data' => ['columns', 'rows', 'totals', 'currency']]);

        // Reports follow permissions: the clerk can't read the stock ledger.
        $clerkToken = $this->clerk->createToken('test')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->assertNotContains('stock-balance', array_column($this->api('GET', '/reports', $clerkToken)->json('data'), 'key'));
        $this->api('GET', '/reports/stock-balance', $clerkToken)->assertNotFound();
    }
}
