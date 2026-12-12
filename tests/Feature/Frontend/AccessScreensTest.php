<?php

namespace Tests\Feature\Frontend;

use App\Billing\PlanChanges;
use App\Filament\App\Pages\ChooseUsersPage;
use App\Filament\App\Resources\Roles\RoleResource;
use App\Filament\App\Resources\SecurityEvents\SecurityEventResource;
use App\Filament\App\Resources\Users\UserResource;
use App\Models\Branch;
use App\Models\DocType;
use App\Models\Plan;
use App\Models\Role;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Models\UserRestriction;
use App\Notices\NoticeDisplay;
use App\Permissions\RoleManager;
use App\Permissions\SecurityLog;
use App\Permissions\UserManager;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;

/** Users, roles, the security log and choosing users on a downgrade, on the React screens (spec §4.9, §4.11, §8.1). */
class AccessScreensTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test';

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->clerk = app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']);
    }

    public function test_admins_create_users_with_roles_and_restrictions(): void
    {
        $role = app(RoleManager::class)->create('Cashier');
        $erbil = Branch::query()->create(['branch_name' => 'Erbil', 'company_id' => $this->company->id]);
        $this->getJson(self::APP.'/next/settings/users/options/branch?search=erb')->assertOk()->assertJson([['value' => (string) $erbil->id, 'label' => 'Erbil']]);

        $this->post(self::APP.'/next/settings/users', [
            'name' => 'Shilan Ahmed', 'email' => 'Shilan@Acme.test', 'password' => 'long-enough-1', 'locale' => 'ckb', 'default_company_id' => null,
            'is_active' => true, 'is_admin' => false, 'roles' => [$role->id], 'restrictions' => ['branch' => [$erbil->id], 'made_up' => [1]],
        ])->assertSessionHasNoErrors();

        $user = User::query()->where('email', 'shilan@acme.test')->sole();
        $this->assertSame('ckb', $user->locale);
        $this->assertSame([$role->id], $user->roleIds());
        $this->assertTrue(UserRestriction::query()->where(['user_id' => $user->id, 'value_id' => $erbil->id])->exists());
        $this->assertSame(3, SecurityEvent::query()->where('subject_user_id', $user->id)->count(), 'Created, roles, restrictions');

        $form = $this->props(self::APP."/next/settings/users/{$user->id}/edit");
        $this->assertSame([(string) $role->id], $form['user']['roles']);
        $this->assertSame([['value' => (string) $erbil->id, 'label' => 'Erbil']], collect($form['restrictable'])->firstWhere('name', 'branch')['chosen']);
        $this->assertContains('Shilan Ahmed', array_column($this->props(self::APP.'/next/settings/users')['users'], 'name'));
    }

    public function test_saving_without_a_password_keeps_it_and_mistakes_appear_at_the_field(): void
    {
        $hash = $this->clerk->password;
        $this->put(self::APP."/next/settings/users/{$this->clerk->id}", ['name' => 'Clerk Two', 'email' => 'clerk@acme.test', 'password' => null, 'locale' => 'en', 'is_active' => true, 'is_admin' => false])
            ->assertSessionHasNoErrors();
        $this->assertSame(['Clerk Two', $hash], [$this->clerk->refresh()->name, $this->clerk->password]);

        $this->post(self::APP.'/next/settings/users', ['name' => 'Copy', 'email' => 'admin@acme.test', 'password' => 'long-enough-1', 'is_active' => true, 'is_admin' => false])
            ->assertSessionHasErrors(['email' => 'A user with the email "admin@acme.test" already exists. Each person signs in with their own email.']);
        $this->put(self::APP."/next/settings/users/{$this->admin->id}", ['name' => $this->admin->name, 'email' => $this->admin->email, 'is_active' => true, 'is_admin' => false])
            ->assertSessionHasErrors(['is_admin' => 'You can\'t remove your own access. Ask another administrator to do it.']);
    }

    public function test_admins_build_a_role_from_the_permission_matrix_and_delete_it(): void
    {
        $company = DocType::named('company');
        $props = $this->props(self::APP.'/next/settings/roles/create');
        $setup = collect($props['modules'])->flatMap(fn ($m) => $m['docTypes'])->firstWhere('id', $company->id);
        $this->assertContains('read', array_column($setup['permissions'], 'value'));

        $this->post(self::APP.'/next/settings/roles', ['name' => 'Accountant', 'max_discount' => '10', 'can_approve' => true, 'permissions' => [$company->id => ['create', 'write']]])
            ->assertSessionHasNoErrors();

        $role = Role::query()->where('name', 'Accountant')->sole();
        $this->assertEqualsCanonicalizing(['read', 'create', 'write'], app(RoleManager::class)->matrix($role)[$company->id]);
        $this->assertSame(['10', true], [(string) (float) $role->max_discount, (bool) $role->can_approve]);
        $edit = $this->props(self::APP."/next/settings/roles/{$role->id}/edit")['role'];
        $this->assertSame('10', $edit['max_discount']);

        $this->put(self::APP."/next/settings/roles/{$role->id}", ['name' => 'Accountant', 'max_discount' => '150'])->assertSessionHasErrors('max_discount');
        $this->assertSame('No users have this role.', $this->props(self::APP.'/next/settings/roles')['roles'][0]['deleteDetail']);
        $this->delete(self::APP."/next/settings/roles/{$role->id}")->assertRedirect('/next/settings/roles');
        $this->assertNull(Role::query()->find($role->id));
    }

    public function test_the_security_log_lists_access_changes_and_filters_them(): void
    {
        app(RoleManager::class)->create('Cashier');

        $role = collect($this->props(self::APP.'/next/settings/security-log')['log']['rows'])->firstWhere('what', 'Role created');
        $this->assertStringContainsString('Cashier', $role['details']);

        $filtered = $this->props(self::APP.'/next/settings/security-log?event='.SecurityLog::USER_CREATED)['log']['rows'];
        $this->assertSame(['User created'], array_unique(array_column($filtered, 'what')));
        $this->assertSame('Clerk', $filtered[0]['affected']);
    }

    public function test_settings_screens_are_for_administrators_only(): void
    {
        $this->actingAs($this->clerk);

        foreach (['users', 'users/create', 'roles', 'naming-series', 'print-formats', 'webhooks', 'security-log'] as $page) {
            $this->get(self::APP."/next/settings/{$page}")->assertForbidden();
        }
        $this->post(self::APP.'/next/settings/roles', ['name' => 'Sneaky'])->assertForbidden();
        $this->assertNull(Role::query()->where('name', 'Sneaky')->first());
    }

    public function test_the_old_addresses_lead_to_the_react_screens(): void
    {
        $this->get(self::APP.'/settings/users')->assertRedirect('/next/settings/users');
        $this->get(self::APP."/settings/users/{$this->clerk->id}/edit")->assertRedirect("/next/settings/users/{$this->clerk->id}/edit");
        $this->get(self::APP.'/settings/security-log?event=x')->assertRedirect('/next/settings/security-log?event=x');

        $this->assertSame(self::APP.'/next/settings/users', UserResource::getUrl());
        $this->assertSame(self::APP.'/next/settings/users/create', UserResource::getUrl('create'));
        $this->assertSame(self::APP."/next/settings/roles/{$this->clerk->id}/edit", RoleResource::getUrl('edit', ['record' => $this->clerk->id]));
        $this->assertSame(self::APP.'/next/settings/security-log', SecurityEventResource::getUrl());
        $this->assertSame(self::APP.'/next/settings/plan-users', ChooseUsersPage::getUrl());
    }

    public function test_a_downgrade_waits_until_the_admin_chooses_who_keeps_access(): void
    {
        $this->get(self::APP.'/next/settings/plan-users')->assertForbidden();
        $dropped = app(UserManager::class)->create(['name' => 'Dropped', 'email' => 'dropped@acme.test', 'password' => 'secret-secret-1']);
        $small = Plan::query()->create(['name' => 'Starter', 'monthly_price' => 20, 'yearly_price' => 200, 'max_users' => 2, 'storage_mb' => 512, 'modules' => array_keys(Plan::OPTIONAL_MODULES)]);
        app(PlanChanges::class)->change($this->tenant, $small, 'yearly');

        $props = $this->props(self::APP.'/next/settings/plan-users');
        $this->assertSame(2, $props['max']);
        $this->assertCount(2, $props['keep']);
        $this->assertContains($this->admin->id, $props['keep'], 'Administrators first');
        $this->assertSame([], $props['banners'], 'The page says it already');
        $this->assertSame(['choose_users'], array_column($this->props(self::APP.'/next/settings/users')['banners'], 'key'));

        $this->post(self::APP.'/next/settings/plan-users', ['keep' => [$this->clerk->id, $dropped->id]])->assertSessionHasErrors('keep');
        $this->post(self::APP.'/next/settings/plan-users', ['keep' => [$this->admin->id, $this->clerk->id]])->assertRedirect('/next');

        $this->assertSame($small->id, (int) $this->tenant->refresh()->plan_id);
        $this->assertSame([true, false], [(bool) $this->clerk->refresh()->is_active, (bool) $dropped->refresh()->is_active], 'Switched off, not deleted');
        $this->assertSame('Done. The Starter plan now applies.', session(NoticeDisplay::SESSION_KEY)[0]['title']);
    }

    /** @return array<string, mixed> */
    private function props(string $url): array
    {
        $props = [];
        $this->get($url)->assertOk()->assertInertia(function (Assert $page) use (&$props) {
            $props = $page->toArray()['props'];
        });

        return $props;
    }
}
