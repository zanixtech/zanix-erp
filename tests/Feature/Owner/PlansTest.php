<?php

namespace Tests\Feature\Owner;

use App\Billing\PlanChanges;
use App\Billing\PlanLimits;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\OwnerUser;
use App\Models\Plan;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Permissions\UserManager;
use App\Reports\ReportRegistry;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Metadata\MetadataTestCase;

class PlansTest extends MetadataTestCase
{
    public function test_modules_outside_the_plan_disappear_for_everyone(): void
    {
        $this->onPlan(['modules' => ['stock', 'selling', 'buying']]); // no POS, no CRM

        $this->assertFalse(app(Permissions::class)->can($this->admin, DocType::named('lead'), PermissionType::Read), 'Not even for an administrator');
        $this->assertTrue(app(Permissions::class)->can($this->admin, DocType::named('sales_invoice'), PermissionType::Read));
        $this->withoutVite();
        $this->get('http://acme.zanix.test/next')->assertOk()->assertInertia(function (Assert $page) {
            $menu = collect($page->toArray()['props']['sidebar'])->pluck('items')->flatten(1)->pluck('label');
            $this->assertTrue($menu->contains('Sales Invoice'));
            $this->assertFalse($menu->contains('Lead'));
            $this->assertFalse($menu->contains('POS Shift'));
        });
        $this->assertFalse(ReportRegistry::canOpen($this->admin, ReportRegistry::all()['crm-leads']));
        $this->get('http://acme.zanix.test/next/crm/pipeline')->assertForbidden();
    }

    public function test_users_and_companies_beyond_the_plan_are_refused(): void
    {
        $this->onPlan(['max_users' => 2, 'max_companies' => 1]);
        $users = app(UserManager::class);
        $users->create(['name' => 'Cashier', 'email' => 'cashier@acme.test', 'password' => 'secret-secret-1']);

        $this->assertRefused(fn () => $users->create(['name' => 'Third', 'email' => 'third@acme.test', 'password' => 'secret-secret-1']), 'Your plan allows 2 active users and you have 2.');
        $this->assertRefused(fn () => app(DocumentService::class)->create(DocType::named('company'), ['name' => 'Second Co', 'abbreviation' => 'SC',
            'default_currency_id' => $this->company->default_currency_id], $this->admin), 'Your plan allows 1 companies');
    }

    public function test_a_downgrade_waits_until_the_admin_chooses_who_keeps_access(): void
    {
        $users = app(UserManager::class);
        $kept = $users->create(['name' => 'Kept', 'email' => 'kept@acme.test', 'password' => 'secret-secret-1']);
        $dropped = $users->create(['name' => 'Dropped', 'email' => 'dropped@acme.test', 'password' => 'secret-secret-1']);
        $small = Plan::query()->create(['name' => 'Starter', 'monthly_price' => 20, 'yearly_price' => 200, 'max_users' => 2, 'storage_mb' => 512, 'modules' => array_keys(Plan::OPTIONAL_MODULES)]);

        $this->assertSame('pending', app(PlanChanges::class)->change($this->tenant, $small, 'yearly'));
        $this->assertSame([null, $small->id], [$this->tenant->refresh()->plan_id, (int) $this->tenant->pending_plan_id]);
        $this->withoutVite();
        $this->get('http://acme.zanix.test/next/settings/plan-users')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Settings/ChooseUsers')->where('max', 2)->etc());

        $this->assertRefused(fn () => app(PlanChanges::class)->keepUsers($this->tenant, [$kept->id, $dropped->id], $this->admin), 'Keep at least one administrator');
        $this->post('http://acme.zanix.test/next/settings/plan-users', ['keep' => [$this->admin->id, $kept->id]])->assertSessionHasNoErrors()->assertRedirect('/next');

        $this->tenant->refresh();
        $this->assertSame([$small->id, null, 512, 'yearly'], [(int) $this->tenant->plan_id, $this->tenant->pending_plan_id, (int) $this->tenant->storage_limit_mb, $this->tenant->billing_cycle]);
        $this->assertSame([true, false], [(bool) $kept->refresh()->is_active, (bool) $dropped->refresh()->is_active], 'Switched off, not deleted');
    }

    public function test_the_owner_creates_and_prices_plans(): void
    {
        tenancy()->end();
        $owner = OwnerUser::factory()->create();
        $owner->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());
        $this->actingAs($owner, 'owner');
        $this->withoutVite();

        $this->post('http://zanix.test/next/owner/plans', ['name' => 'Business', 'monthly_price' => '49', 'yearly_price' => '490', 'max_users' => '10', 'storage_mb' => '5120',
            'modules' => ['stock', 'selling', 'buying', 'pos'], 'is_public' => true, 'is_active' => true])->assertSessionHasNoErrors()->assertRedirect('/next/owner/plans');

        $plan = Plan::query()->where('name', 'Business')->sole();
        $this->assertSame(['49.00', 10, ['stock', 'selling', 'buying', 'pos']], [$plan->monthly_price, $plan->max_users, $plan->modules]);
        $this->get('http://zanix.test/next/owner/plans')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/Plans')
            ->where('plans.0.name', 'Business')->where('plans.0.monthly', '$49.00'));
        $this->get('http://zanix.test/next/owner/customers')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/Customers')
            ->where('customers.rows.0.name', 'Acme Trading'));
    }

    private function onPlan(array $values): Plan
    {
        $plan = Plan::query()->create($values + ['name' => 'Test plan', 'monthly_price' => 10, 'yearly_price' => 100, 'storage_mb' => 1024, 'modules' => array_keys(Plan::OPTIONAL_MODULES)]);
        $this->tenant->forceFill(['plan_id' => $plan->id])->save();
        app(PlanLimits::class)->forget();

        return $plan;
    }

    private function assertRefused(callable $action, string $contains): void
    {
        try {
            $action();
            $this->fail('Expected a refusal');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($contains, collect($e->errors())->flatten()->join(' '));
        }
    }
}
