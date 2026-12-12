<?php

namespace Tests\Feature\Owner;

use App\Billing\Backups;
use App\Billing\Lifecycle;
use App\Enums\TenantStatus;
use App\Filament\Owner\Resources\Customers\CustomerResource;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\OwnerUser;
use App\Models\Role;
use App\Models\Tenant;
use App\Notices\NoticeDisplay;
use App\Tenancy\TenantBanner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Metadata\MetadataTestCase;

class LifecycleTest extends MetadataTestCase
{
    public function test_a_trial_then_paid_period_then_grace_decide_the_status(): void
    {
        $lifecycle = app(Lifecycle::class);
        $this->tenant->forceFill(['status' => TenantStatus::Trial, 'trial_ends_at' => now()->subHour(), 'paid_until' => null])->save();

        $this->artisan('zanix:billing:daily')->assertSuccessful();
        $this->assertSame([TenantStatus::ReadOnly, 'The free trial ended on '.now()->toDateString().'.'], [$this->tenant->refresh()->status, $this->tenant->status_reason]);

        $lifecycle->paidUntil($this->tenant, now()->subDay()->toDateString());
        $this->assertSame(TenantStatus::Active, $this->tenant->status, 'One day of grace after the paid period');
        $this->travel(1)->days();
        $lifecycle->refresh($this->tenant);
        $this->assertSame(TenantStatus::ReadOnly, $this->tenant->status);
        $this->assertStringContainsString('The subscription ended on', $this->tenant->status_reason);
    }

    public function test_read_only_means_everything_can_be_seen_but_nothing_changed(): void
    {
        $this->withoutVite();
        $this->tenant->forceFill(['status' => TenantStatus::ReadOnly, 'status_reason' => 'The free trial ended on 2026-10-01.'])->save();

        $this->get('http://acme.zanix.test/next/d/customer')->assertOk();
        $this->assertStringContainsString('Zanix is read-only: The free trial ended on 2026-10-01.', TenantBanner::text());
        foreach ([
            fn () => app(DocumentService::class)->create(DocType::named('brand'), ['brand_name' => 'Bosch'], $this->admin),
            fn () => Role::query()->create(['name' => 'Cashier']),
        ] as $change) {
            try {
                $change();
                $this->fail('A read-only customer changed something');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('Everything can be seen, but not changed.', $e->errors()['access'][0]);
            }
        }
    }

    public function test_a_suspended_customer_is_locked_out_until_resumed(): void
    {
        app(Lifecycle::class)->suspend($this->tenant, 'Unpaid invoice, call 0750 000 0000.');

        $this->get('http://acme.zanix.test/login')->assertForbidden()->assertSee('Unpaid invoice, call 0750 000 0000.');

        $this->tenant->forceFill(['trial_ends_at' => now()->addDays(5)])->save();
        app(Lifecycle::class)->resume($this->tenant);
        $this->assertSame(TenantStatus::Trial, $this->tenant->refresh()->status, 'Back to what the dates say');
        $this->get('http://acme.zanix.test/login')->assertRedirect(); // in again (signed in already, so on to the dashboard)

        app(Lifecycle::class)->suspend($this->tenant, 'Again.');
        $this->withToken($this->admin->createToken('test')->plainTextToken)->getJson('http://acme.zanix.test/api/v1/doctypes')->assertForbidden()
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'suspended'));
    }

    public function test_a_cancelled_customer_is_deleted_after_30_days_with_a_final_backup_kept_90_days(): void
    {
        Storage::fake('local');
        tenancy()->end();
        $gone = $this->provisionTenant('gone');
        app(Lifecycle::class)->cancel($gone);
        $this->assertSame([TenantStatus::Cancelled, now()->addDays(30)->toDateString()], [$gone->refresh()->status, $gone->delete_after->toDateString()]);
        $this->tenant->forceFill(['status' => TenantStatus::Active, 'paid_until' => now()->addYear()])->save(); // the other customer stays put

        $this->travel(29)->days();
        $this->artisan('zanix:billing:daily')->assertSuccessful();
        $this->assertNotNull(Tenant::query()->find($gone->id), 'Still kept on day 29');

        $this->travel(2)->days();
        $this->artisan('zanix:billing:daily')->assertSuccessful();
        $this->assertNull(Tenant::query()->find($gone->id));
        $backup = DB::table('tenant_backups')->where('tenant_id', $gone->id)->sole();
        $this->assertTrue(Storage::disk('local')->exists($backup->path));
        $this->assertGreaterThan(10000, $backup->size, 'A real dump of the database');

        $this->travel(91)->days();
        $this->assertSame(1, app(Backups::class)->purge());
        $this->assertFalse(Storage::disk('local')->exists($backup->path));
    }

    public function test_the_owner_creates_and_deletes_a_customer_from_the_portal(): void
    {
        Storage::fake('local');
        tenancy()->end();
        $this->signInOwner(OwnerUser::factory()->create(['name' => 'Aga']));
        $list = 'http://zanix.test/next/owner/customers';

        $this->from($list)->post($list, ['company' => 'Rwanga Foods', 'subdomain' => 'acme', 'admin_name' => 'Rebin', 'admin_email' => 'rebin@rwanga.example',
            'admin_password' => 'a-long-password-1', 'currency' => 'IQD', 'chart' => config('zanix.default_chart'), 'locale' => 'ckb', 'billing_cycle' => 'monthly'])
            ->assertRedirect($list)->assertSessionHasErrors(['subdomain' => 'The subdomain "acme" is already used by another company. Choose another one.']);
        $this->from($list)->post($list, ['company' => 'Rwanga Foods', 'subdomain' => 'rwanga', 'admin_name' => 'Rebin', 'admin_email' => 'rebin@rwanga.example',
            'admin_password' => 'a-long-password-1', 'currency' => 'IQD', 'chart' => config('zanix.default_chart'), 'locale' => 'ckb', 'billing_cycle' => 'monthly'])
            ->assertRedirect($list)->assertSessionHasNoErrors();
        $customer = Tenant::query()->where('name', 'Rwanga Foods')->sole();
        $this->assertSame([TenantStatus::Trial, 'rwanga'], [$customer->status, $customer->subdomain()]);
        $this->assertStringContainsString('Rwanga Foods is ready at', collect(session(NoticeDisplay::SESSION_KEY))->last()['title']);

        $this->from($list)->delete("{$list}/{$customer->id}", ['confirm' => 'Rwanga'])->assertSessionHasErrors(['confirm' => 'Type the name exactly: Rwanga Foods']);
        $this->assertNotNull(Tenant::query()->find($customer->id), 'A wrong name deletes nothing');
        $this->from($list)->delete("{$list}/{$customer->id}", ['confirm' => 'Rwanga Foods'])->assertRedirect($list)->assertSessionHasNoErrors();
        $this->assertNull(Tenant::query()->find($customer->id));
        $this->assertSame('Aga', DB::table('tenant_backups')->where('tenant_id', $customer->id)->value('made_by'));
    }

    public function test_the_team_suspends_resumes_cancels_and_extends_trials_from_the_customer_list(): void
    {
        tenancy()->end();
        $this->signInOwner(OwnerUser::factory()->create());
        $row = "http://zanix.test/next/owner/customers/{$this->tenant->id}";
        $this->tenant->forceFill(['status' => TenantStatus::Trial, 'trial_ends_at' => now()->addDays(3), 'paid_until' => null])->save();

        $this->post("{$row}/extend-trial", ['days' => 91])->assertSessionHasErrors('days');
        $this->post("{$row}/extend-trial", ['days' => 7])->assertSessionHasNoErrors();
        $this->assertSame(now()->addDays(10)->toDateString(), $this->tenant->refresh()->trial_ends_at->toDateString());

        $this->post("{$row}/suspend", ['reason' => ''])->assertSessionHasErrors('reason');
        $this->post("{$row}/suspend", ['reason' => 'Unpaid invoice.'])->assertSessionHasNoErrors();
        $this->assertSame([TenantStatus::Suspended, 'Unpaid invoice.'], [$this->tenant->refresh()->status, $this->tenant->status_reason]);
        $this->post("{$row}/suspend", ['reason' => 'Again.'])->assertSessionHasErrors('status');
        $this->post("{$row}/resume")->assertSessionHasNoErrors();
        $this->assertSame(TenantStatus::Trial, $this->tenant->refresh()->status);

        $this->post("{$row}/cancel")->assertSessionHasNoErrors();
        $this->assertSame([TenantStatus::Cancelled, now()->addDays(30)->toDateString()], [$this->tenant->refresh()->status, $this->tenant->delete_after->toDateString()]);
        $this->assertSame('Acme Trading is cancelled; the data is deleted on '.now()->addDays(30)->toDateString().'.', collect(session(NoticeDisplay::SESSION_KEY))->last()['title']);
        $this->post("{$row}/undo-cancel")->assertSessionHasNoErrors();
        $this->assertSame([TenantStatus::Trial, null], [$this->tenant->refresh()->status, $this->tenant->delete_after]);
    }

    public function test_the_old_customer_list_address_leads_to_the_react_screen(): void
    {
        tenancy()->end();
        $this->signInOwner(OwnerUser::factory()->create());

        $this->get('http://zanix.test/owner/customers')->assertRedirect('/next/owner/customers');
        $this->assertSame('http://zanix.test/next/owner/customers', CustomerResource::getUrl());
    }

    private function signInOwner(OwnerUser $owner): void
    {
        $owner->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());
        $this->actingAs($owner, 'owner');
        $this->withoutVite();
    }
}
