<?php

namespace Tests\Feature\Platform;

use Filament\Facades\Filament;
use Filament\Support\Colors\Color;
use Tests\TestCase;

class BrandingTest extends TestCase
{
    public function test_every_panel_uses_zanix_red_as_primary(): void
    {
        foreach (Filament::getPanels() as $panel) {
            $this->assertSame(Color::hex('#C8102E'), $panel->getColors()['primary'], $panel->getId());
        }
    }

    public function test_filament_spinners_are_replaced_by_the_zanix_spinner(): void
    {
        $html = \Filament\Support\generate_loading_indicator_html()->toHtml();

        $this->assertStringContainsString('zx-btn-spin', $html);
        $this->assertStringContainsString('fi-loading-indicator', $html);
    }

    public function test_panel_pages_carry_favicons_theme_colour_and_the_page_loader(): void
    {
        $this->get('http://zanix.test/owner/login')
            ->assertOk()
            ->assertSee('<meta name="theme-color" content="#C8102E">', false)
            ->assertSee('id="zx-page"', false)
            ->assertSee('zanix-loader', false)
            ->assertSee('zanix-erp', false);
    }
}
