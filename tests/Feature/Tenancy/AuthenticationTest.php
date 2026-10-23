<?php

namespace Tests\Feature\Tenancy;

use App\Models\OwnerUser;
use App\Models\User;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\TenantTestCase;

class AuthenticationTest extends TenantTestCase
{
    public function test_a_tenant_admin_signs_in_with_email_and_password(): void
    {
        $tenant = $this->provisionTenant('acme');
        tenancy()->initialize($tenant);
        Filament::setCurrentPanel('app');

        Livewire::test(Login::class)
            ->fillForm(['email' => 'admin@acme.test', 'password' => 'correct-horse-battery'])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $this->assertAuthenticatedAs(User::sole(), 'web');
    }

    public function test_a_user_of_one_tenant_cannot_sign_in_to_another(): void
    {
        $this->provisionTenant('acme');
        $other = $this->provisionTenant('other', ['companyName' => 'Other Co', 'adminEmail' => 'boss@other.test']);
        tenancy()->initialize($other);
        Filament::setCurrentPanel('app');

        Livewire::test(Login::class)
            ->fillForm(['email' => 'admin@acme.test', 'password' => 'correct-horse-battery'])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        $this->assertGuest('web');
    }

    public function test_owner_staff_sign_in_to_the_owner_portal(): void
    {
        $owner = OwnerUser::factory()->create(['email' => 'aga@zanix.test']);
        Filament::setCurrentPanel('owner');

        Livewire::test(Login::class)
            ->fillForm(['email' => 'aga@zanix.test', 'password' => 'password'])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $this->assertAuthenticatedAs($owner, 'owner');
    }

    public function test_inactive_owner_staff_cannot_use_the_owner_portal(): void
    {
        $owner = OwnerUser::factory()->create(['is_active' => false]);

        $this->assertFalse($owner->canAccessPanel(Filament::getPanel('owner')));
        $this->assertFalse($owner->canAccessPanel(Filament::getPanel('app')));
    }
}
