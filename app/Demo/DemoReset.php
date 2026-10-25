<?php

namespace App\Demo;

use App\Enums\TenantStatus;
use App\Models\DocType;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use App\Permissions\PermissionType;
use App\Permissions\RoleManager;
use App\Setup\SetupWizard;
use App\Tenancy\NewTenant;
use App\Tenancy\TenantProvisioner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Makes the shared demo company afresh (spec §9.1: reset by the Zanix team, never
 * automatically): the old one goes (no backup: it's sample data), a new one is
 * made with sample data and a demo user who may use every document but not the
 * settings, and it never runs out.
 */
class DemoReset
{
    public function run(): Tenant
    {
        $subdomain = (string) config('zanix.demo_subdomain');
        $old = Tenant::query()->whereHas('domains', fn ($q) => $q->where('domain', $subdomain))->first();
        $old?->delete();

        $tenant = app(TenantProvisioner::class)->provision(new NewTenant(
            subdomain: $subdomain, companyName: 'Zanix Demo Trading', adminName: 'Zanix', adminEmail: 'admin@zanix.demo',
            adminPassword: Str::password(24), currency: 'IQD', locale: 'en',
        ), reservedAllowed: true);
        $tenant->forceFill(['status' => TenantStatus::Active, 'paid_until' => '2099-12-31', 'trial_ends_at' => null, 'plan_id' => null])->save();

        $tenant->run(function () {
            $admin = User::query()->where('is_admin', true)->firstOrFail();
            auth()->setUser($admin);
            app(DemoSeeder::class)->run($admin);
            Setting::put(SetupWizard::PENDING, false);

            $roles = app(RoleManager::class);
            $role = $roles->create('Demo');
            $everything = [PermissionType::Read->value, PermissionType::Write->value, PermissionType::Create->value, PermissionType::Submit->value,
                PermissionType::Cancel->value, PermissionType::Backdate->value];
            $roles->setPermissions($role, DocType::query()->where('is_child', false)->pluck('id')->mapWithKeys(fn ($id) => [$id => $everything])->all());
            $roles->setControls($role, null, true); // approves discounts and refunds itself
            $user = User::query()->create(['name' => 'Demo user', 'email' => Demo::EMAIL, 'password' => Str::password(24), 'locale' => 'en',
                'default_company_id' => DB::table('companies')->value('id'), 'is_admin' => false, 'is_active' => true, 'email_verified_at' => now()]);
            $user->roles()->attach($role);
        });

        return $tenant->refresh();
    }
}
