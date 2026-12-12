<?php

namespace Tests\Feature\Frontend;

use App\Dashboard\DashboardWidgets;
use App\Filament\App\Pages\Dashboard;
use App\Filament\App\Pages\DesktopPage;
use App\Filament\App\Pages\ReportPage;
use App\Filament\App\Pages\SetupPage;
use App\Models\Release;
use App\Models\Setting;
use App\Permissions\UserManager;
use App\Setup\SetupWizard;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;

/** The home page (dashboard) and the Desktop on the React screens (spec §4.13); the Filament ones are switched off. */
class HomeScreenTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_the_home_page_shows_the_dashboard_widgets_the_user_may_see(): void
    {
        $props = $this->props(self::APP.'/next');

        $this->assertSame(['business_overview', 'sales_chart', 'to_do'], array_column($props['widgets'], 'key'), 'No rates or batches missing: no empty reminder boxes');
        $overview = $props['widgets'][0]['data'];
        $this->assertSame('Acme Trading', $overview['heading']);
        $this->assertSame(['Sales this month', 'Customers owe you', 'You owe suppliers', 'Cash and bank'], array_column($overview['stats'], 'label'));
        $this->assertStringStartsWith(self::APP.'/next/reports/', $overview['stats'][1]['url']);
        $this->assertCount(12, $props['widgets'][1]['data']['months']);
        $this->assertSame([], $props['widgets'][2]['data']['items']);
        $this->assertSame(['business_overview', 'sales_chart', 'to_do'], array_column($props['arrangement'], 'key'));
    }

    public function test_each_person_arranges_their_own_dashboard(): void
    {
        $this->post(self::APP.'/next/dashboard', ['widgets' => [
            ['key' => 'to_do', 'show' => true], ['key' => 'sales_chart', 'show' => false], ['key' => 'made_up', 'show' => true],
        ]])->assertRedirect();

        $this->assertSame(['order' => ['to_do', 'sales_chart'], 'hidden' => ['sales_chart']], $this->admin->refresh()->dashboard);
        $props = $this->props(self::APP.'/next');
        $this->assertSame(['to_do', 'business_overview'], array_column($props['widgets'], 'key'), 'Placed ones first; ones not placed keep the standard order after them');
        $this->assertSame([['key' => 'to_do', 'show' => true], ['key' => 'sales_chart', 'show' => false], ['key' => 'business_overview', 'show' => true]],
            array_map(fn ($r) => ['key' => $r['key'], 'show' => $r['show']], $props['arrangement']));

        $this->delete(self::APP.'/next/dashboard')->assertRedirect();
        $this->assertNull($this->admin->refresh()->dashboard);
    }

    public function test_people_only_see_what_their_roles_allow(): void
    {
        $this->actingAs(app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']));

        $this->assertSame(['to_do'], array_column($this->props(self::APP.'/next')['widgets'], 'key'));
        $this->assertSame([], $this->props(self::APP.'/next/desktop')['actions']);
    }

    public function test_a_new_customers_administrator_is_sent_to_the_setup_wizard_first(): void
    {
        Setting::put(SetupWizard::PENDING, true);

        $this->get(self::APP.'/next')->assertRedirect(SetupPage::getUrl());
    }

    public function test_the_desktop_shows_actions_shortcuts_and_modules_and_is_customized_per_person(): void
    {
        $props = $this->props(self::APP.'/next/desktop');
        $this->assertContains('New Sales Invoice', array_column($props['actions'], 'label'));
        $this->assertContains('Accounts Receivable', array_column($props['shortcuts'], 'label'));
        $this->assertSame('Selling', $props['modules'][0]['label']);
        $this->assertSame('shopping-bag', $props['modules'][0]['icon']);
        $this->assertSame(8, $props['maxActions']);

        $this->post(self::APP.'/next/desktop', ['actions' => ['new:item', 'new:made_up', 'new:sales_invoice'], 'shortcuts' => ['/reports/stock-balance', '/not/a/page', '/d/customer']])->assertRedirect();
        $this->assertSame(['actions' => ['new:item', 'new:sales_invoice'], 'shortcuts' => ['/reports/stock-balance', '/d/customer']], $this->admin->refresh()->desktop);
        $props = $this->props(self::APP.'/next/desktop');
        $this->assertSame(['New Item', 'New Sales Invoice'], array_column($props['actions'], 'label'));
        $this->assertSame([self::APP.'/next/reports/stock-balance', self::APP.'/next/d/customer'], array_column($props['shortcuts'], 'url'));

        $this->delete(self::APP.'/next/desktop')->assertRedirect();
        $this->assertNull($this->admin->refresh()->desktop);
    }

    public function test_the_old_dashboard_desktop_and_report_addresses_lead_to_the_react_screens(): void
    {
        $this->get(self::APP.'/')->assertRedirect('/next');
        $this->get(self::APP.'/desktop')->assertRedirect('/next/desktop');
        $this->get(self::APP.'/reports/trial-balance?company_id=1')->assertRedirect('/next/reports/trial-balance?company_id=1');

        $this->assertSame(self::APP.'/next', Dashboard::getUrl());
        $this->assertSame(self::APP.'/next/desktop', DesktopPage::getUrl());
        $this->assertSame(self::APP.'/next/reports/trial-balance', ReportPage::getUrl(['report' => 'trial-balance']));
        $this->assertSame(DashboardWidgets::STANDARD, (new DashboardWidgets($this->admin))->arranged());
    }

    public function test_every_react_screen_shows_the_banners_and_offers_administrators_the_update(): void
    {
        Setting::put(SetupWizard::PENDING, true);
        Release::query()->create(['version' => '1.1.0', 'notes' => '- **Faster** till', 'published_at' => now(), 'is_mandatory' => true]);

        $props = $this->props(self::APP.'/next/d/customer');
        $this->assertSame(['setup'], array_column($props['banners'], 'key'));
        $this->assertSame(['label' => 'Finish setup', 'url' => SetupPage::getUrl()], $props['banners'][0]['link']);
        $this->assertSame('1.1.0', $props['update']['version']);
        $this->assertSame('This update is required.', $props['update']['required']);
        $this->assertStringContainsString('<strong>Faster</strong>', $props['update']['notesHtml']);

        $this->post(self::APP.'/zx/update/later')->assertRedirect();
        $this->assertNull($this->props(self::APP.'/next/d/customer')['update'], '"Later" until the next sign-in');
    }

    public function test_only_administrators_get_the_setup_banner_and_the_update(): void
    {
        Setting::put(SetupWizard::PENDING, true);
        Release::query()->create(['version' => '1.1.0', 'notes' => '- Faster till', 'published_at' => now()]);
        $this->actingAs(app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']));

        $this->get(self::APP.'/next')->assertInertia(fn (Assert $page) => $page->where('banners', [])->where('update', null)->etc());
    }

    public function test_each_user_arranges_their_own_sidebar(): void
    {
        $this->post(self::APP.'/next/sidebar', ['modules' => ['accounting', 'stock', 'made_up']])->assertRedirect();
        $this->assertSame(['order' => ['accounting', 'stock']], $this->admin->refresh()->sidebar);
        $this->assertSame(['accounting', 'stock', 'selling'], array_slice(array_column(array_slice($this->props(self::APP.'/next')['sidebar'], 1), 'key'), 0, 3));

        $this->delete(self::APP.'/next/sidebar')->assertRedirect();
        $this->assertNull($this->admin->refresh()->sidebar);
    }

    /** @return array<string, mixed> */
    private function props(string $url): array
    {
        $props = [];
        $this->get($url)->assertOk()->assertInertia(function (Assert $page) use (&$props) {
            $props = $page->toArray()['props'];
        });

        return $props;
    }
}
