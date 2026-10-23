<?php

namespace Tests\Feature\Permissions;

use App\Metadata\CustomFieldManager;
use App\Metadata\DocumentService;
use App\Metadata\FieldDefaults;
use App\Metadata\LinkOptions;
use App\Models\Branch;
use App\Models\DocType;
use App\Models\NamingSeries;
use App\Models\Role;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Permissions\PermissionDenied;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Permissions\RoleManager;
use App\Permissions\SecurityLog;
use App\Permissions\UserManager;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class PermissionsTest extends MetadataTestCase
{
    private User $clerk;

    private DocType $orders;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orders = $this->createTestOrderDocType();
        NamingSeries::query()->create(['doc_type_id' => $this->orders->id, 'pattern' => 'ORD-.####']);
        $this->clerk = app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']);
    }

    public function test_administrators_may_do_everything_and_others_nothing_by_default(): void
    {
        $permissions = app(Permissions::class);

        $this->assertTrue($permissions->can($this->admin, $this->orders, PermissionType::Cancel));
        $this->assertFalse($permissions->can($this->clerk, $this->orders, PermissionType::Read));
    }

    public function test_roles_grant_permissions_and_ticking_anything_includes_seeing(): void
    {
        $this->grant($this->clerk, 'Order clerk', [$this->orders->id => ['create', 'submit']]);
        $permissions = app(Permissions::class);

        $this->assertTrue($permissions->can($this->clerk, $this->orders, PermissionType::Read));
        $this->assertTrue($permissions->can($this->clerk, $this->orders, PermissionType::Create));
        $this->assertTrue($permissions->can($this->clerk, $this->orders, PermissionType::Submit));
        $this->assertFalse($permissions->can($this->clerk, $this->orders, PermissionType::Cancel));
        $this->assertTrue($permissions->can($this->clerk, DocType::named('test_order_item'), PermissionType::Create), 'Lines follow their document');
    }

    public function test_permissions_from_several_roles_add_up(): void
    {
        $this->grant($this->clerk, 'Seller', [$this->orders->id => ['create']]);
        $this->grant($this->clerk, 'Supervisor', [$this->orders->id => ['cancel']]);

        $this->assertTrue(app(Permissions::class)->can($this->clerk, $this->orders, PermissionType::Create));
        $this->assertTrue(app(Permissions::class)->can($this->clerk, $this->orders, PermissionType::Cancel));
    }

    public function test_permissions_that_do_not_apply_are_ignored(): void
    {
        $role = $this->grant($this->clerk, 'Setup', [DocType::named('company')->id => ['read', 'submit', 'backdate']]);

        $this->assertSame([DocType::named('company')->id => ['read']], app(RoleManager::class)->matrix($role));
    }

    public function test_every_step_checks_its_permission_and_says_how_to_get_it(): void
    {
        $service = app(DocumentService::class);

        $this->assertDenied(fn () => $service->create($this->orders, $this->orderData(), $this->clerk),
            'You don\'t have permission to create Test Order. Ask an administrator to give one of your roles the "Create" permission for Test Order.');

        $this->grant($this->clerk, 'Order clerk', [$this->orders->id => ['create']]);
        $order = $service->create($this->orders, $this->orderData(), $this->clerk);

        $this->assertDenied(fn () => $service->update($order, ['notes' => 'x'], $this->clerk), 'You don\'t have permission to change Test Order. Ask an administrator to give one of your roles the "Change" permission for Test Order.');
        $this->assertDenied(fn () => $service->submit($order, $this->clerk), 'You don\'t have permission to submit Test Order. Ask an administrator to give one of your roles the "Submit" permission for Test Order.');
        $this->assertDenied(fn () => $service->delete($order, $this->clerk), 'You don\'t have permission to delete Test Order. Ask an administrator to give one of your roles the "Delete" permission for Test Order.');

        $service->submit($order);
        $this->assertDenied(fn () => $service->cancel($order->fresh(), $this->clerk), 'You don\'t have permission to cancel Test Order. Ask an administrator to give one of your roles the "Cancel" permission for Test Order.');
    }

    public function test_past_dates_need_the_backdate_permission(): void
    {
        $this->grant($this->clerk, 'Order clerk', [$this->orders->id => ['create', 'write']]);
        $service = app(DocumentService::class);

        try {
            $service->create($this->orders, $this->orderData(['posting_date' => now()->subDay()->toDateString()]), $this->clerk);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $e) {
            $this->assertStringStartsWith('Posting Date is in the past ('.now()->subDay()->toDateString().'). You can only use today or a later date;', $e->errors()['posting_date'][0]);
        }

        $order = $service->create($this->orders, $this->orderData(), $this->clerk);
        $this->travel(2)->days();
        $service->update($order, ['notes' => 'Edited later; the date did not change'], $this->clerk);

        $this->grant($this->clerk, 'Back office', [$this->orders->id => ['backdate']]);
        $old = $service->create($this->orders, $this->orderData(['posting_date' => '2025-01-15']), $this->clerk);
        $this->assertSame('2025-01-15', $old->posting_date->toDateString());
    }

    public function test_restricted_users_only_see_and_use_their_branches(): void
    {
        $erbil = Branch::query()->create(['branch_name' => 'Erbil', 'company_id' => $this->company->id]);
        $duhok = Branch::query()->create(['branch_name' => 'Duhok', 'company_id' => $this->company->id]);
        $branches = DocType::named('branch');
        $this->grant($this->clerk, 'Branch viewer', [$branches->id => ['read']]);
        app(UserManager::class)->setRestrictions($this->clerk, $branches, [$erbil->id]);
        $this->actingAs($this->clerk);

        $permissions = app(Permissions::class);
        $visible = $permissions->scope($branches->newDocumentQuery(), $branches, $this->clerk)->pluck('branch_name')->all();

        $this->assertSame(['Erbil'], $visible);
        $this->assertTrue($permissions->canSee($this->clerk, $branches, $erbil->id));
        $this->assertFalse($permissions->canSee($this->clerk, $branches, $duhok->id));
        $this->assertSame([$erbil->id => 'Erbil'], app(LinkOptions::class)->search('branch', null));
    }

    public function test_documents_linking_to_a_restricted_record_are_filtered_and_checked(): void
    {
        $other = app(DocumentService::class)->create(DocType::named('company'), ['name' => 'Second Co', 'abbreviation' => 'SC', 'default_currency_id' => $this->currencyId('USD')]);
        $this->grant($this->clerk, 'Order clerk', [$this->orders->id => ['create']]);
        app(UserManager::class)->setRestrictions($this->clerk, DocType::named('company'), [$this->company->id]);
        $service = app(DocumentService::class);

        $mine = $service->create($this->orders, $this->orderData(), $this->clerk);
        $theirs = $service->create($this->orders, $this->orderData(['company_id' => $other->id]));

        $visible = app(Permissions::class)->scope($this->orders->newDocumentQuery(), $this->orders, $this->clerk)->pluck('id')->all();
        $this->assertSame([$mine->id], $visible);
        $this->assertNotContains($theirs->id, $visible);

        try {
            $service->create($this->orders, $this->orderData(['company_id' => $other->id]), $this->clerk);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $e) {
            $this->assertSame('You can only use the Company records you have access to for Company. Choose one from the list, or ask an administrator for access.', $e->errors()['company_id'][0]);
        }
    }

    public function test_a_user_restricted_to_one_record_gets_it_filled_in(): void
    {
        $erbil = Branch::query()->create(['branch_name' => 'Erbil', 'company_id' => $this->company->id]);
        app(CustomFieldManager::class)->add($this->orders, ['label' => 'Branch', 'fieldtype' => 'link', 'options' => 'branch']);
        app(UserManager::class)->setRestrictions($this->clerk, DocType::named('branch'), [$erbil->id]);

        $defaults = app(FieldDefaults::class)->for(DocType::named('test_order'), $this->clerk, $this->company);

        $this->assertSame($erbil->id, $defaults['custom_branch']);
    }

    public function test_access_changes_are_written_to_the_security_log(): void
    {
        $roles = app(RoleManager::class);
        $role = $roles->create('Cashier');
        $roles->setPermissions($role, [$this->orders->id => ['create']]);
        $roles->setPermissions($role, [$this->orders->id => ['create']]); // no change, no entry
        app(UserManager::class)->setRoles($this->clerk, [$role->id]);
        app(UserManager::class)->update($this->clerk, ['name' => 'Clerk', 'is_admin' => true]);

        $events = SecurityEvent::query()->orderBy('id')->get();
        $this->assertSame([
            SecurityLog::USER_CREATED, SecurityLog::ROLE_CREATED, SecurityLog::ROLE_PERMISSIONS_CHANGED,
            SecurityLog::USER_ROLES_CHANGED, SecurityLog::USER_ADMIN_CHANGED,
        ], $events->pluck('event')->all());

        $this->assertSame(['added' => ['See', 'Create']], $events[2]->details['changes']['Test Order']);
        $this->assertSame(['added' => ['Cashier']], array_intersect_key($events[3]->details, ['added' => 1]));
        $this->assertSame($this->admin->id, $events[3]->user_id, 'The log says who made the change');
        $this->assertSame($this->clerk->id, $events[3]->subject_user_id);
    }

    public function test_administrators_cannot_lock_themselves_or_everyone_out(): void
    {
        $users = app(UserManager::class);

        $this->assertValidation(fn () => $users->update($this->admin, ['name' => 'Admin', 'is_admin' => false]), 'is_admin', 'You can\'t remove your own access. Ask another administrator to do it.');
        $this->assertValidation(fn () => $users->update($this->admin, ['name' => 'Admin', 'is_active' => false]), 'is_active', 'You can\'t remove your own access. Ask another administrator to do it.');

        $this->actingAs($this->clerk);
        $this->assertValidation(fn () => $users->update($this->admin, ['name' => 'Admin', 'is_admin' => false]), 'is_admin', 'Acme Admin is the only active administrator. Make someone else an administrator first.');
    }

    private function grant(User $user, string $roleName, array $matrix): Role
    {
        $roles = app(RoleManager::class);
        $role = Role::query()->where('name', $roleName)->first() ?? $roles->create($roleName);
        $roles->setPermissions($role, $matrix);
        app(UserManager::class)->setRoles($user, [...$user->roleIds(), $role->id]);

        return $role;
    }

    private function orderData(array $overrides = []): array
    {
        return $overrides + ['customer_name' => 'Jaff Home', 'amount' => '100'];
    }

    private function assertDenied(callable $call, string $message): void
    {
        try {
            $call();
            $this->fail("Expected: {$message}");
        } catch (PermissionDenied $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    private function assertValidation(callable $call, string $key, string $message): void
    {
        try {
            $call();
            $this->fail("Expected: {$message}");
        } catch (ValidationException $e) {
            $this->assertSame($message, $e->errors()[$key][0] ?? null, json_encode($e->errors()));
        }
    }
}
