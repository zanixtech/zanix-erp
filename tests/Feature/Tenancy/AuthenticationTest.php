<?php

namespace Tests\Feature\Tenancy;

use App\Models\OwnerUser;
use App\Models\User;
use Tests\TenantTestCase;

class AuthenticationTest extends TenantTestCase
{
    public function test_a_tenant_admin_signs_in_with_email_and_password(): void
    {
        $tenant = $this->provisionTenant('acme');
        tenancy()->initialize($tenant);

        $this->post('http://acme.zanix.test/next/login', ['email' => 'admin@acme.test', 'password' => 'correct-horse-battery'])
            ->assertSessionHasNoErrors()->assertRedirect('/next');

        $this->assertAuthenticatedAs(User::sole(), 'web');
    }

    public function test_a_user_of_one_tenant_cannot_sign_in_to_another(): void
    {
        $this->provisionTenant('acme');
        $other = $this->provisionTenant('other', ['companyName' => 'Other Co', 'adminEmail' => 'boss@other.test']);

        $this->post('http://other.zanix.test/next/login', ['email' => 'admin@acme.test', 'password' => 'correct-horse-battery'])
            ->assertSessionHasErrors('email');

        $this->assertGuest('web');
    }

    public function test_owner_staff_sign_in_to_the_owner_portal(): void
    {
        $owner = OwnerUser::factory()->create(['email' => 'aga@zanix.test']);

        $this->post('http://zanix.test/next/owner/login', ['email' => 'aga@zanix.test', 'password' => 'password'])
            ->assertSessionHasNoErrors()->assertRedirect('/next/owner');

        $this->assertAuthenticatedAs($owner, 'owner');
    }

    public function test_inactive_owner_staff_cannot_use_the_owner_portal(): void
    {
        $owner = OwnerUser::factory()->create(['email' => 'old@zanix.test', 'is_active' => false]);

        $this->post('http://zanix.test/next/owner/login', ['email' => 'old@zanix.test', 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest('owner');

        // Turned off while signed in: refused on the next request.
        $this->actingAs($owner, 'owner')->get('http://zanix.test/next/owner/profile')->assertForbidden();
    }
}
