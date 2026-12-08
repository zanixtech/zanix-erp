<?php

namespace Tests\Feature\Platform;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\OwnerUser;
use Filament\Facades\Filament;
use Filament\Support\Colors\Color;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class BrandingTest extends TestCase
{
    // The panel pages read languages from the central database; it must exist even when this test runs first.
    use RefreshDatabase;

    public function test_every_panel_uses_zanix_red_as_primary(): void
    {
        foreach (Filament::getPanels() as $panel) {
            $primary = $panel->getColors()['primary'];
            $this->assertSame(Color::convertToOklch('#C8102E'), $primary[600], "{$panel->getId()}: buttons use Zanix Red");
            $this->assertSame(Color::convertToOklch('#7A0E1E'), $primary[800], "{$panel->getId()}: Deep Red for emphasis");
        }
    }

    public function test_filament_spinners_are_replaced_by_the_zanix_spinner(): void
    {
        $html = \Filament\Support\generate_loading_indicator_html()->toHtml();

        $this->assertStringContainsString('zx-btn-spin', $html);
        $this->assertStringContainsString('fi-loading-indicator', $html);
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
