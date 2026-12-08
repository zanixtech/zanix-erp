<?php

namespace Tests\Feature\Permissions;

use App\Models\Branch;
use App\Models\DocType;
use App\Models\User;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;

/** Creating users and roles, their errors and the security log are proved on the React screens by Tests\Feature\Frontend\AccessScreensTest. */
class PermissionPagesTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test';

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->clerk = app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']);
    }

    public function test_a_user_without_access_is_told_what_is_missing(): void
    {
        $this->signInAs($this->clerk);

        $this->get(self::APP.'/next/d/company')
            ->assertForbidden()
            ->assertSee('Ask an administrator to give one of your roles the &quot;See&quot; permission for Company.', false);
        $this->get(self::APP.'/next/d/company/'.$this->company->id)->assertForbidden();
        $this->assertNotContains('Company', $this->sidebarLabels());
    }

    public function test_read_only_users_see_records_but_cannot_change_them(): void
    {
        $this->grant(['company' => ['read']]);
        $this->signInAs($this->clerk);

        $this->get(self::APP.'/next/d/company')->assertOk()->assertInertia(fn (Assert $page) => $page->where('createUrl', null)->etc());
        $this->get(self::APP.'/next/d/company/'.$this->company->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('values.name', 'Acme Trading')
            ->where('editable', false)
            ->missing('steps.delete')
            ->etc());
        $this->get(self::APP.'/next/d/company/new')->assertForbidden();
        $taxId = $this->company->tax_id;
        $this->put(self::APP.'/next/d/company/'.$this->company->id, ['values' => ['tax_id' => '999']]);
        $this->delete(self::APP.'/next/d/company/'.$this->company->id);
        $this->assertSame($taxId, $this->company->fresh()->tax_id, 'Neither saved nor deleted');
    }

    public function test_restricted_users_only_list_their_branches_and_others_do_not_exist_for_them(): void
    {
        $erbil = Branch::query()->create(['branch_name' => 'Erbil', 'company_id' => $this->company->id]);
        $duhok = Branch::query()->create(['branch_name' => 'Duhok', 'company_id' => $this->company->id]);
        $this->grant(['branch' => ['read']]);
        app(UserManager::class)->setRestrictions($this->clerk, DocType::named('branch'), [$erbil->id]);
        $this->signInAs($this->clerk);

        $props = [];
        $this->get(self::APP.'/next/d/branch')->assertOk()->assertInertia(function (Assert $page) use (&$props) {
            $props = $page->toArray()['props'];
        });
        $this->assertSame([$erbil->id], array_column($props['list']['rows'], 'id'));
        $this->assertStringContainsString('Erbil', json_encode($props['list']['rows']));
        $this->assertStringNotContainsString('Duhok', json_encode($props['list']['rows']));
        $this->get(self::APP.'/next/d/branch/'.$duhok->id)->assertNotFound();
    }

    public function test_settings_screens_are_for_administrators_only(): void
    {
        $this->signInAs($this->clerk);

        $this->get(self::APP.'/next/settings/users')->assertForbidden();
        $this->get(self::APP.'/next/settings/roles')->assertForbidden();
        $this->get(self::APP.'/next/settings/security-log')->assertForbidden();
    }

    public function test_admin_screens_answer_over_http(): void
    {
        $this->get(self::APP.'/next/settings/users')->assertOk()->assertSee('Acme Admin');
        $this->get(self::APP.'/next/settings/users/create')->assertOk();
        $this->get(self::APP."/next/settings/users/{$this->clerk->id}/edit")->assertOk();
        $this->get(self::APP.'/next/settings/roles/create')->assertOk();
        $this->get(self::APP.'/next/settings/security-log')->assertOk();
        $this->get(self::APP.'/next/profile')->assertOk();
    }

    private function signInAs(User $user): void
    {
        $this->flushSession();
        $this->actingAs($user);
    }

    /** @return list<string> */
    private function sidebarLabels(): array
    {
        $labels = [];
        $this->get(self::APP.'/next')->assertOk()->assertInertia(function (Assert $page) use (&$labels) {
            $labels = collect($page->toArray()['props']['sidebar'])->pluck('items')->flatten(1)->pluck('label')->all();
        });

        return $labels;
    }

    /** @param array<string, list<string>> $byDocType */
    private function grant(array $byDocType): void
    {
        $role = app(RoleManager::class)->create('Test role');
        app(RoleManager::class)->setPermissions($role, collect($byDocType)->mapWithKeys(fn ($p, $name) => [DocType::named($name)->id => $p])->all());
        app(UserManager::class)->setRoles($this->clerk, [$role->id]);
    }
}
