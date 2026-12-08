<?php

namespace Tests\Feature\Tenancy;

use Tests\TenantTestCase;

class TenantRoutingTest extends TenantTestCase
{
    public function test_a_tenant_subdomain_serves_the_erp_login(): void
    {
        $this->provisionTenant('acme');

        $this->withoutVite();
        $this->get('http://acme.zanix.test/login')->assertRedirect('/next/login');
        $this->get('http://acme.zanix.test/next/login')
            ->assertOk()
            ->assertSee('Zanix ERP');
    }

    public function test_guests_on_a_tenant_are_sent_to_its_login(): void
    {
        $this->provisionTenant('acme');

        $this->get('http://acme.zanix.test/')->assertRedirect('http://acme.zanix.test/next');
        $this->get('http://acme.zanix.test/next')->assertRedirect('http://acme.zanix.test/next/login');
    }

    public function test_an_unknown_subdomain_gets_a_clear_not_found_page(): void
    {
        $this->get('http://nobody.zanix.test/login')
            ->assertNotFound()
            ->assertSee('There is no Zanix company at nobody.zanix.test.', false);
    }

    public function test_the_main_domain_serves_the_website_and_owner_portal(): void
    {
        $this->get('http://zanix.test/')->assertOk();
        $this->withoutVite();
        $this->get('http://zanix.test/owner/login')->assertRedirect('/next/owner/login');
        $this->get('http://zanix.test/next/owner/login')->assertOk()->assertSee('Zanix ERP');
    }

    public function test_the_owner_portal_is_not_reachable_from_a_tenant_subdomain(): void
    {
        $this->provisionTenant('acme');

        $this->get('http://acme.zanix.test/owner/login')->assertNotFound();
    }

    public function test_the_erp_is_not_reachable_on_the_main_domain(): void
    {
        $this->get('http://zanix.test/login')->assertNotFound();
    }
}
