<?php

namespace Tests\Feature\Platform;

use App\Desktop\DesktopLinks;
use App\Filament\App\Pages\DesktopPage;
use App\Permissions\UserManager;
use Livewire\Livewire;
use Tests\Feature\Metadata\MetadataTestCase;

class DesktopTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test';

    public function test_the_desktop_shows_quick_actions_shortcuts_and_every_module(): void
    {
        $html = $this->get(self::APP.'/desktop')->assertOk()
            ->assertSee('New Sales Invoice')->assertSee('New Quotation')
            ->assertSee('Point of Sale')->assertSee('Accounts Receivable')
            ->getContent();

        preg_match_all('/class="zx-desk-tile-label">([^<]+)</', $html, $m);
        $labels = array_map(fn ($l) => html_entity_decode(trim($l)), $m[1]);
        $modules = array_slice($labels, array_search('Selling', $labels, true));
        $this->assertSame(['Selling', 'POS', 'Stock', 'Buying', 'Accounting', 'CRM', 'Reports', 'Setup', 'Settings', 'Users and permissions'], $modules, 'Modules in the sidebar order');
    }

    public function test_each_user_picks_and_orders_their_own_actions_and_shortcuts(): void
    {
        Livewire::test(DesktopPage::class)->callAction('customize', ['actions' => [['key' => 'new:made_up']], 'shortcuts' => [['key' => '/not/a/page']]]);
        $this->assertNull($this->admin->refresh()->desktop, 'Only actions and shortcuts from the lists');

        Livewire::test(DesktopPage::class)->callAction('customize', [
            'actions' => [['key' => 'new:item'], ['key' => 'new:sales_invoice']],
            'shortcuts' => [['key' => '/reports/stock-balance'], ['key' => '/d/customer']],
        ]);

        $this->assertSame(['actions' => ['new:item', 'new:sales_invoice'], 'shortcuts' => ['/reports/stock-balance', '/d/customer']], $this->admin->refresh()->desktop);
        $links = new DesktopLinks($this->admin);
        $this->assertSame(['New Item', 'New Sales Invoice'], array_column($links->actions(), 'label'));
        $this->assertSame(['Stock Balance', 'Customer'], array_column($links->shortcuts(), 'label'));

        $this->admin->forceFill(['desktop' => ['actions' => [], 'shortcuts' => []]])->save();
        $this->get(self::APP.'/desktop')->assertOk()->assertDontSee('New Sales Invoice')->assertDontSee('zx-desk-actions', false)->assertSee('Selling');
    }

    public function test_people_only_get_what_their_roles_allow(): void
    {
        $this->actingAs(app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']));

        $links = new DesktopLinks(auth()->user());
        $this->assertSame([], $links->actions());
        $this->assertSame([], $links->shortcuts());
        $this->assertArrayNotHasKey('selling', $links->modules());
        $this->get(self::APP.'/desktop')->assertOk()->assertDontSee('New Sales Invoice');
    }
}
