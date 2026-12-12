<?php

namespace Tests\Feature;

use App\Demo\Demo;
use App\Demo\DemoReset;
use App\Enums\TenantStatus;
use App\Jobs\ResetDemo;
use App\Models\OwnerUser;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserSession;
use App\Notices\NoticeDisplay;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Metadata\MetadataTestCase;

class DemoTest extends MetadataTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_a_reset_makes_a_lasting_demo_with_sample_data_and_a_demo_user(): void
    {
        tenancy()->end();
        $demo = app(DemoReset::class)->run();

        $this->assertSame([TenantStatus::Active, '2099-12-31', 'demo'], [$demo->status, $demo->paid_until->toDateString(), $demo->subdomain()]);
        $demo->run(function () {
            $user = User::query()->where('email', Demo::EMAIL)->sole();
            $this->assertSame([false, ['Demo']], [(bool) $user->is_admin, $user->roles->pluck('name')->all()]);
            $this->assertSame([9, 5, 4, 1], [DB::table('items')->count(), DB::table('sales_invoices')->where('docstatus', 1)->count(), DB::table('leads')->count(), DB::table('pos_profiles')->count()]);
            $this->assertSame('8.000000', (string) DB::table('bins')->where('item_id', DB::table('items')->where('name', 'AC-18')->value('id'))->value('actual_qty'), '12 bought, 4 sold');
        });

        $this->get('http://zanix.test/')->assertSee('Try demo')->assertSee($demo->url('demo'), false);

        $again = app(DemoReset::class)->run();
        $this->assertNull(Tenant::query()->find($demo->id), 'The old demo is replaced');
        $this->assertSame(1, Tenant::query()->whereHas('domains', fn ($q) => $q->where('domain', 'demo'))->count());
        $this->assertNotSame($demo->id, $again->id);
    }

    public function test_visitors_enter_with_one_click_without_a_device_limit_and_cant_touch_the_demo_users_own_screens(): void
    {
        tenancy()->end();
        $demo = app(DemoReset::class)->run();
        auth()->logout();

        $this->get('http://demo.zanix.test/demo')->assertRedirect('/');
        $this->get('http://demo.zanix.test/next')->assertOk()->assertSee('This is the shared Zanix demo');
        $this->get('http://demo.zanix.test/next/profile')->assertForbidden();
        $this->get('http://demo.zanix.test/next/profile/two-factor')->assertForbidden();
        $this->get('http://demo.zanix.test/my-sessions')->assertRedirect('http://demo.zanix.test/next/my-sessions');
        $this->get('http://demo.zanix.test/next/my-sessions')->assertForbidden();
        $this->get('http://demo.zanix.test/next/api-tokens')->assertForbidden();
        $this->get('http://demo.zanix.test/next/d/customer')->assertOk();

        $demo->run(function () {
            $user = User::query()->where('email', Demo::EMAIL)->sole();
            foreach (range(1, 3) as $n) {
                UserSession::query()->create(['token' => (string) Str::uuid(), 'user_id' => $user->id, 'device_id' => 'visitor-'.$n, 'device_label' => 'Visitor',
                    'status' => UserSession::ACTIVE, 'last_active_at' => now()]);
            }
        });
        auth()->logout();
        $this->flushSession();
        $this->get('http://demo.zanix.test/demo')->assertRedirect('/');
        $this->get('http://demo.zanix.test/next')->assertOk(); // not sent to "too many devices"
    }

    public function test_the_team_resets_the_demo_from_the_owner_portal(): void
    {
        Queue::fake();
        tenancy()->end();
        $owner = OwnerUser::factory()->create();
        $owner->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());
        $this->actingAs($owner, 'owner');

        $this->get('http://zanix.test/next/owner/demo')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/Demo')->where('demo', null));
        $this->post('http://zanix.test/next/owner/demo/reset')->assertRedirect();
        $this->assertSame('Resetting the demo…', collect(session(NoticeDisplay::SESSION_KEY))->last()['title'] ?? null);
        Queue::assertPushed(ResetDemo::class, fn ($job) => $job->ownerId === $owner->id);
    }
}
