<?php

namespace Tests\Feature\Owner;

use App\Enums\OwnerRole;
use App\Filament\Owner\Resources\Plans\PlanResource;
use App\Models\OwnerUser;
use App\Models\Plan;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Metadata\MetadataTestCase;

/** Owner portal → Plans on React (spec §3, §8.1). */
class OwnerPlansScreenTest extends MetadataTestCase
{
    private const URL = 'http://zanix.test/next/owner/plans';

    private Plan $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = Plan::query()->create(['name' => 'Business', 'monthly_price' => 49, 'yearly_price' => 490, 'max_users' => 10, 'storage_mb' => 5120,
            'modules' => ['stock', 'pos'], 'sort' => 2]);
        Plan::query()->create(['name' => 'Starter', 'monthly_price' => 1250, 'yearly_price' => 12000, 'storage_mb' => 512, 'modules' => [], 'sort' => 1, 'is_active' => false]);
        $this->tenant->forceFill(['plan_id' => $this->business->id, 'storage_limit_mb' => 5120])->save();
        tenancy()->end();
        $this->withoutVite();
    }

    public function test_the_list_shows_prices_limits_and_customers_in_website_order(): void
    {
        $this->signIn(OwnerRole::Finance);

        $this->get(self::URL)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/Plans')
            ->where('createUrl', '/next/owner/plans/create')
            ->has('plans', 2)
            ->where('plans.0.name', 'Starter')
            ->where('plans.0.monthly', '$1,250.00')
            ->where('plans.0.users', null)
            ->where('plans.0.storage', '512 MB')
            ->where('plans.0.customers', 0)
            ->where('plans.0.active', false)
            ->where('plans.1.name', 'Business')
            ->where('plans.1.yearly', '$490.00')
            ->where('plans.1.users', 10)
            ->where('plans.1.companies', null)
            ->where('plans.1.storage', '5 GB')
            ->where('plans.1.modules', ['Stock', 'POS'])
            ->where('plans.1.customers', 1)
            ->where('plans.1.editUrl', "/next/owner/plans/{$this->business->id}/edit"));

        $this->get(self::URL.'?search=busi')->assertInertia(fn (Assert $page) => $page->has('plans', 1)->where('plans.0.name', 'Business')->where('search', 'busi'));
    }

    public function test_a_new_plan_is_saved_and_the_list_follows(): void
    {
        $this->signIn(OwnerRole::Owner);
        $this->get(self::URL.'/create')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/PlanForm')
            ->where('plan', null)->has('modules', count(Plan::OPTIONAL_MODULES))->where('saveUrl', '/next/owner/plans')->where('listUrl', '/next/owner/plans'));

        $this->post(self::URL, ['name' => 'Enterprise', 'sort' => '3', 'description' => 'For large groups', 'monthly_price' => '199.5', 'yearly_price' => '1990',
            'max_users' => '', 'max_companies' => '5', 'storage_mb' => '20480', 'modules' => ['crm', 'stock'], 'is_public' => false, 'is_active' => true])
            ->assertSessionHasNoErrors()->assertRedirect('/next/owner/plans');

        $plan = Plan::query()->where('name', 'Enterprise')->sole();
        $this->assertSame(['199.50', null, 5, 20480, ['stock', 'crm'], false, true, 3],
            [$plan->monthly_price, $plan->max_users, $plan->max_companies, $plan->storage_mb, $plan->modules, $plan->is_public, $plan->is_active, $plan->sort]);
    }

    public function test_a_changed_storage_limit_reaches_the_customers_on_the_plan(): void
    {
        $this->signIn(OwnerRole::Finance);
        $url = self::URL."/{$this->business->id}";
        $this->get("{$url}/edit")->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/PlanForm')
            ->where('plan.name', 'Business')->where('plan.monthly_price', '49.00')->where('plan.max_users', '10')->where('plan.max_companies', '')
            ->where('plan.storage_mb', '5120')->where('plan.modules', ['stock', 'pos'])->where('saveUrl', "/next/owner/plans/{$this->business->id}"));

        $this->put($url, ['name' => 'Business', 'sort' => '2', 'monthly_price' => '59', 'yearly_price' => '590', 'max_users' => '10', 'max_companies' => '',
            'storage_mb' => '10240', 'modules' => ['stock', 'pos'], 'is_public' => true, 'is_active' => true])
            ->assertSessionHasNoErrors()->assertRedirect('/next/owner/plans');

        $this->assertSame(['59.00', 10240], [$this->business->refresh()->monthly_price, $this->business->storage_mb]);
        $this->assertSame(10240, (int) $this->tenant->refresh()->storage_limit_mb);
    }

    public function test_mistakes_are_shown_at_the_fields(): void
    {
        $this->signIn(OwnerRole::Owner);

        $this->from(self::URL.'/create')->post(self::URL, ['name' => 'Business', 'monthly_price' => '-1', 'yearly_price' => '', 'max_users' => '0', 'storage_mb' => '0',
            'modules' => ['payroll']])
            ->assertRedirect('/next/owner/plans/create')
            ->assertSessionHasErrors(['name', 'monthly_price', 'yearly_price', 'max_users', 'storage_mb', 'modules.0']);
        $this->assertStringContainsString('A plan named "Business" already exists', session('errors')->first('name'));
        $this->assertSame(2, Plan::query()->count());

        // Its own name is not taken.
        $this->put(self::URL."/{$this->business->id}", ['name' => 'Business', 'monthly_price' => '49', 'yearly_price' => '490', 'storage_mb' => '5120'])->assertSessionHasNoErrors();
    }

    public function test_support_staff_never_see_plans(): void
    {
        $this->signIn(OwnerRole::Support);

        $this->get(self::URL)->assertForbidden();
        $this->get(self::URL.'/create')->assertForbidden();
        $this->get(self::URL."/{$this->business->id}/edit")->assertForbidden();
        $this->post(self::URL, ['name' => 'Sneaky', 'monthly_price' => '1', 'yearly_price' => '1', 'storage_mb' => '1'])->assertForbidden();
        $this->put(self::URL."/{$this->business->id}", ['name' => 'Business', 'monthly_price' => '0', 'yearly_price' => '0', 'storage_mb' => '1'])->assertForbidden();
        $this->assertSame('49.00', $this->business->refresh()->monthly_price);
        $this->assertFalse(Plan::query()->where('name', 'Sneaky')->exists());
    }

    public function test_the_old_addresses_lead_to_the_react_screen(): void
    {
        $this->signIn(OwnerRole::Owner);

        $this->get('http://zanix.test/owner/plans')->assertRedirect('/next/owner/plans');
        $this->get("http://zanix.test/owner/plans/{$this->business->id}/edit")->assertRedirect("/next/owner/plans/{$this->business->id}/edit");
        $this->assertSame('http://zanix.test/next/owner/plans/create', PlanResource::getUrl('create'));
    }

    private function signIn(OwnerRole $role): OwnerUser
    {
        $owner = OwnerUser::factory()->create(['role' => $role]);
        $owner->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());
        $this->actingAs($owner, 'owner');

        return $owner;
    }
}
