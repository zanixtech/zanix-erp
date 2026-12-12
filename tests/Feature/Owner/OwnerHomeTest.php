<?php

namespace Tests\Feature\Owner;

use App\Billing\Payments;
use App\Enums\OwnerRole;
use App\Enums\TenantStatus;
use App\Models\OwnerUser;
use App\Models\Plan;
use App\Models\Tenant;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Metadata\MetadataTestCase;

/** The owner portal's React dashboard (spec §8.2): numbers, money only for those who see it (§8.7), signups, trials ending. */
class OwnerHomeTest extends MetadataTestCase
{
    private const HOME = 'http://zanix.test/next/owner';

    protected function setUp(): void
    {
        parent::setUp();
        // Acme pays yearly for a $480 plan ($40 a month) and paid $49 this month.
        $plan = Plan::query()->create(['name' => 'Business', 'monthly_price' => 49, 'yearly_price' => 480, 'storage_mb' => 1024, 'modules' => array_keys(Plan::OPTIONAL_MODULES)]);
        app(Payments::class)->record($this->tenant, '49', 1, 'cash', now()->toDateString(), null, null, 'Owner');
        $this->tenant->forceFill(['status' => TenantStatus::Active, 'plan_id' => $plan->id, 'billing_cycle' => 'yearly', 'paid_until' => now()->addYear()])->save();
        tenancy()->end();

        $this->customer('Beta Stores', 'beta', TenantStatus::Trial, now()->addDays(3)->addHour(), now()->subMonthsNoOverflow(2));
        $this->customer('Gamma Foods', 'gamma', TenantStatus::Trial, now()->addDays(30), now());
        $this->customer('Delta Steel', 'delta', TenantStatus::ReadOnly, now()->subMonth(), now()->subMonthsNoOverflow(13));
        Filament::setCurrentPanel('owner');
        $this->withoutVite();
    }

    public function test_the_dashboard_shows_the_numbers_signups_and_trials_ending(): void
    {
        $this->signIn(OwnerRole::Owner);

        $this->get(self::HOME)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/Home')
            ->where('stats.active', 1)
            ->where('stats.trial', 2)
            ->where('stats.endingSoon', 1)
            ->where('stats.endingSoonText', '1 ends this week')
            ->where('stats.readOnly', 1)
            ->where('stats.newThisMonth', 2)
            ->where('stats.money.receivedThisMonth', '$49.00')
            ->where('stats.money.receivedLastMonth', '$0.00')
            ->where('stats.money.expectedPerMonth', '$40.00')
            ->has('signups', 12)
            ->where('signups.11.month', now()->format('Y-m'))
            ->where('signups.11.count', 2)
            ->where('signups.11.label', now()->format('M Y'))
            ->where('signups.9.month', now()->subMonthsNoOverflow(2)->format('Y-m'))
            ->where('signups.9.count', 1)
            ->where('signups.0.count', 0)
            ->has('trials', 1)
            ->where('trials.0.name', 'Beta Stores')
            ->where('trials.0.address', 'beta')
            ->where('trials.0.trialEnds', now()->addDays(3)->addHour()->toDateString())
            ->where('trials.0.trialEndsIn', fn (string $text) => str_contains($text, '3 days'))
            ->where('trials.0.signedUp', now()->subMonthsNoOverflow(2)->toDateString())
            ->etc());
    }

    public function test_support_staff_get_no_money(): void
    {
        $this->signIn(OwnerRole::Support);

        $this->get(self::HOME)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/Home')
            ->where('stats.active', 1)
            ->missing('stats.money')
            ->etc());

        $this->signIn(OwnerRole::Finance);
        $this->get(self::HOME)->assertOk()->assertInertia(fn (Assert $page) => $page->where('stats.money.expectedPerMonth', '$40.00')->etc());
    }

    public function test_no_trial_ending_gives_an_empty_list(): void
    {
        Tenant::query()->where('name', 'Beta Stores')->update(['trial_ends_at' => now()->addDays(20)]);
        $this->signIn(OwnerRole::Owner);

        $this->get(self::HOME)->assertOk()->assertInertia(fn (Assert $page) => $page->has('trials', 0)
            ->where('stats.endingSoon', 0)->where('stats.endingSoonText', 'none end this week')->etc());
    }

    public function test_staff_without_two_factor_cannot_see_it(): void
    {
        $this->actingAs(OwnerUser::factory()->create(['role' => OwnerRole::Owner]), 'owner');

        $this->get(self::HOME)->assertRedirect();
    }

    private function signIn(OwnerRole $role): OwnerUser
    {
        $owner = OwnerUser::factory()->create(['role' => $role]);
        $owner->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());
        $this->actingAs($owner, 'owner');

        return $owner;
    }

    /** A customer record only: its creation events would create and migrate a database. */
    private function customer(string $name, string $subdomain, TenantStatus $status, $trialEnds, $createdAt): Tenant
    {
        $tenant = Tenant::withoutEvents(fn () => Tenant::query()->create([
            'id' => (string) Str::uuid(), 'name' => $name, 'status' => $status, 'app_version' => config('zanix.version'), 'trial_ends_at' => $trialEnds,
        ]));
        $tenant->forceFill(['created_at' => $createdAt])->saveQuietly();
        $tenant->domains()->create(['domain' => $subdomain]);

        return $tenant;
    }
}
