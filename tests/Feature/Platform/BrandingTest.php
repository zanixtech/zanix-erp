<?php

namespace Tests\Feature\Platform;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\OwnerUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class BrandingTest extends TestCase
{
    // The screens read languages from the central database; it must exist even when this test runs first.
    use RefreshDatabase;

    public function test_the_screens_use_zanix_red_and_deep_red(): void
    {
        $theme = (string) file_get_contents(resource_path('js/inertia/app.css'));

        $this->assertStringContainsString('--color-zanix-red: '.strtolower(config('zanix.colors.red')).';', $theme, 'Buttons and links use Zanix Red');
        $this->assertStringContainsString('--color-zanix-deep-red: '.strtolower(config('zanix.colors.deep_red')).';', $theme, 'Deep Red for emphasis');
        $this->assertSame(['#C8102E', '#7A0E1E'], [config('zanix.colors.red'), config('zanix.colors.deep_red')]);
    }

    public function test_screens_carry_favicons_theme_colour_and_the_page_loader(): void
    {
        $this->withoutVite();
        $owner = OwnerUser::factory()->create();
        $owner->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());
        $this->actingAs($owner, 'owner')->get('http://zanix.test/next/owner')
            ->assertOk()
            ->assertSee('<meta name="theme-color" content="#C8102E">', false)
            ->assertSee('favicon.ico', false)
            ->assertSee('id="zx-page"', false);
    }

    public function test_navigations_inside_the_app_do_not_ship_the_first_paint_loader(): void
    {
        // The first-paint loader belongs to the first page load only; moving
        // between screens gets JSON, so no loader markup is left on screen.
        $owner = OwnerUser::factory()->create();
        $owner->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());
        $this->actingAs($owner, 'owner')->get('http://zanix.test/next/owner', ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
            ->assertOk()
            ->assertHeader('X-Inertia', 'true')
            ->assertDontSee('zx-page', false);
    }
}
