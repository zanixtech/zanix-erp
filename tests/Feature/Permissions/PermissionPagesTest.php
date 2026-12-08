<?php

namespace Tests\Feature\Permissions;

use App\Filament\App\Pages\Documents\CreateDocument;
use App\Filament\App\Pages\Documents\EditDocument;
use App\Filament\App\Pages\Documents\ListDocuments;
use App\Filament\App\Resources\Roles\Pages\CreateRole;
use App\Filament\App\Resources\SecurityEvents\Pages\ListSecurityEvents;
use App\Filament\App\Resources\Users\Pages\CreateUser;
use App\Filament\App\Resources\Users\Pages\EditUser;
use App\Models\Branch;
use App\Models\DocType;
use App\Models\Role;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Models\UserRestriction;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use Livewire\Livewire;
use Tests\Feature\Metadata\MetadataTestCase;

class PermissionPagesTest extends MetadataTestCase
{
    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clerk = app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']);
    }

    public function test_a_user_without_access_is_told_what_is_missing(): void
    {
        $this->withoutVite();
        $this->actingAs($this->clerk);

        Livewire::test(ListDocuments::class, ['doctype' => 'company'])
            ->assertForbidden();
        $this->get('http://acme.zanix.test/next/d/company')
            ->assertForbidden()
            ->assertSee('Ask an administrator to give one of your roles the &quot;See&quot; permission for Company.', false);
        $this->assertNotContains('Company', collect(ListDocuments::getNavigationItems())->map->getLabel()->all());
    }

    public function test_read_only_users_see_records_but_cannot_change_them(): void
    {
        $this->grant(['company' => ['read']]);
        $this->actingAs($this->clerk);

        Livewire::test(ListDocuments::class, ['doctype' => 'company'])
            ->assertOk()
            ->assertActionHidden('create');
        Livewire::test(EditDocument::class, ['doctype' => 'company', 'id' => $this->company->id])
            ->assertOk()
            ->assertSchemaComponentExists('name', checkComponentUsing: fn ($c) => $c->isDisabled())
            ->assertActionHidden('delete')
            ->assertDontSee('Save changes');
        Livewire::test(CreateDocument::class, ['doctype' => 'company'])->assertForbidden();
    }

    public function test_restricted_users_only_list_their_branches_and_others_do_not_exist_for_them(): void
    {
        $erbil = Branch::query()->create(['branch_name' => 'Erbil', 'company_id' => $this->company->id]);
        $duhok = Branch::query()->create(['branch_name' => 'Duhok', 'company_id' => $this->company->id]);
        $this->grant(['branch' => ['read']]);
        app(UserManager::class)->setRestrictions($this->clerk, DocType::named('branch'), [$erbil->id]);
        $this->actingAs($this->clerk);

        Livewire::test(ListDocuments::class, ['doctype' => 'branch'])
            ->assertCountTableRecords(1)
            ->assertSee('Erbil')
            ->assertDontSee('Duhok');
        Livewire::test(EditDocument::class, ['doctype' => 'branch', 'id' => $duhok->id])->assertNotFound();
    }

    public function test_admins_create_users_with_roles_and_restrictions(): void
    {
        $role = app(RoleManager::class)->create('Cashier');
        $erbil = Branch::query()->create(['branch_name' => 'Erbil', 'company_id' => $this->company->id]);

        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Shilan Ahmed', 'email' => 'Shilan@Acme.test', 'password' => 'long-enough-1', 'locale' => 'ckb',
                'is_active' => true, 'roles' => [$role->id], 'restrictions' => ['branch' => [$erbil->id]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $user = User::query()->where('email', 'shilan@acme.test')->sole();
        $this->assertSame('ckb', $user->locale);
        $this->assertSame([$role->id], $user->roleIds());
        $this->assertTrue(UserRestriction::query()->where(['user_id' => $user->id, 'value_id' => $erbil->id])->exists());
        $this->assertSame(3, SecurityEvent::query()->where('subject_user_id', $user->id)->count(), 'Created, roles, restrictions');
    }

    public function test_user_form_errors_appear_at_the_field(): void
    {
        Livewire::test(CreateUser::class)
            ->fillForm(['name' => 'Copy', 'email' => 'admin@acme.test', 'password' => 'long-enough-1'])
            ->call('create')
            ->assertHasFormErrors(['email' => 'A user with the email "admin@acme.test" already exists. Each person signs in with their own email.']);

        Livewire::test(EditUser::class, ['record' => $this->admin->id])
            ->fillForm(['is_admin' => false])
            ->call('save')
            ->assertHasFormErrors(['is_admin' => 'You can\'t remove your own access. Ask another administrator to do it.']);
    }

    public function test_admins_build_a_role_from_the_permission_matrix(): void
    {
        $company = DocType::named('company');

        Livewire::test(CreateRole::class)
            ->fillForm(['name' => 'Accountant', 'permissions' => [$company->id => ['create', 'write']]])
            ->call('create')
            ->assertHasNoFormErrors();

        $role = Role::query()->where('name', 'Accountant')->sole();
        $this->assertEqualsCanonicalizing(['read', 'create', 'write'], app(RoleManager::class)->matrix($role)[$company->id]);
    }

    public function test_the_security_log_lists_access_changes(): void
    {
        app(RoleManager::class)->create('Cashier');

        Livewire::test(ListSecurityEvents::class)
            ->assertOk()
            ->assertSee('Role created')
            ->assertSee('Cashier');
    }

    public function test_settings_screens_are_for_administrators_only(): void
    {
        $this->actingAs($this->clerk);

        $this->get('http://acme.zanix.test/next/settings/users')->assertForbidden();
        $this->get('http://acme.zanix.test/next/settings/roles')->assertForbidden();
        $this->get('http://acme.zanix.test/next/settings/security-log')->assertForbidden();
    }

    public function test_admin_screens_answer_over_http(): void
    {
        $this->withoutVite();
        $this->get('http://acme.zanix.test/next/settings/users')->assertOk()->assertSee('Acme Admin');
        $this->get('http://acme.zanix.test/next/settings/users/create')->assertOk();
        $this->get("http://acme.zanix.test/next/settings/users/{$this->clerk->id}/edit")->assertOk();
        $this->get('http://acme.zanix.test/next/settings/roles/create')->assertOk();
        $this->get('http://acme.zanix.test/next/settings/security-log')->assertOk();
        $this->get('http://acme.zanix.test/next/profile')->assertOk();
    }

    /** @param array<string, list<string>> $byDocType */
    private function grant(array $byDocType): void
    {
        $role = app(RoleManager::class)->create('Test role');
        app(RoleManager::class)->setPermissions($role, collect($byDocType)->mapWithKeys(fn ($p, $name) => [DocType::named($name)->id => $p])->all());
        app(UserManager::class)->setRoles($this->clerk, [$role->id]);
    }
}
