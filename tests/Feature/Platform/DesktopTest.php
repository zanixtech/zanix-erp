<?php

namespace Tests\Feature\Platform;

use App\Desktop\DesktopLinks;
use App\Permissions\UserManager;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;

class DesktopTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test';

    public function test_the_desktop_shows_quick_actions_shortcuts_and_every_module(): void
    {
        $desk = $this->desktop();
        $this->assertContains('New Sales Invoice', array_column($desk['actions'], 'label'));
        $this->assertContains('New Quotation', array_column($desk['actions'], 'label'));
        $this->assertContains('Point of Sale', array_column($desk['shortcuts'], 'label'));
        $this->assertContains('Accounts Receivable', array_column($desk['shortcuts'], 'label'));

        $modules = array_column($desk['modules'], 'label');
        $this->assertSame(['Selling', 'POS', 'Buying', 'Stock', 'Items', 'Accounting', 'CRM', 'Reports', 'Settings and users'], $modules, 'Modules in the sidebar order');

        $links = collect($desk['modules'])->keyBy('module')->map(fn (array $m) => collect($m['links']));
        $this->assertSame(['Payment', 'Journal Entry', 'General Ledger', 'Chart of Accounts'], $links['accounting']->where('front', true)->pluck('label')->sortBy(fn ($l) => array_search($l, ['Payment', 'Journal Entry', 'General Ledger', 'Chart of Accounts']))->values()->all());
        $this->assertSame(['Daily work', 'Cash and bank', 'Books and assets', 'Setup'], $links['accounting']->pluck('group')->unique()->values()->all());
        $this->assertSame(['Financial', 'Customers and suppliers', 'Sales', 'POS', 'Stock'], $links['reports']->pluck('group')->unique()->values()->all(), 'Every report has its heading, none under Other');
        $this->assertSame(4, $links['reports']->where('front', true)->count());
        $this->assertSame(4, $links['settings']->where('front', true)->count());
        $this->assertSame('selling', collect($desk['shortcuts'])->firstWhere('label', 'Customer')['app']);
    }

    public function test_each_user_picks_and_orders_their_own_actions_and_shortcuts(): void
    {
        $this->post(self::APP.'/next/desktop', ['actions' => ['new:made_up'], 'shortcuts' => ['/not/a/page']])->assertRedirect();
        $this->assertSame(['actions' => [], 'shortcuts' => []], $this->admin->refresh()->desktop, 'Only actions and shortcuts from the lists');

        $this->post(self::APP.'/next/desktop', [
            'actions' => ['new:item', 'new:sales_invoice', 'new:item'],
            'shortcuts' => ['/reports/stock-balance', '/d/customer'],
        ])->assertRedirect();

        $this->assertSame(['actions' => ['new:item', 'new:sales_invoice'], 'shortcuts' => ['/reports/stock-balance', '/d/customer']], $this->admin->refresh()->desktop);
        $links = new DesktopLinks($this->admin);
        $this->assertSame(['New Item', 'New Sales Invoice'], array_column($links->actions(), 'label'));
        $this->assertSame(['Stock Balance', 'Customer'], array_column($links->shortcuts(), 'label'));

        $this->admin->forceFill(['desktop' => ['actions' => [], 'shortcuts' => []]])->save();
        $desk = $this->desktop();
        $this->assertSame([], $desk['actions']);
        $this->assertSame('Selling', $desk['modules'][0]['label']);
    }

    public function test_people_only_get_what_their_roles_allow(): void
    {
        $this->actingAs(app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']));

        $links = new DesktopLinks(auth()->user());
        $this->assertSame([], $links->actions());
        $this->assertSame([], $links->shortcuts());
        $this->assertArrayNotHasKey('selling', $links->modules());
        $this->assertSame([], $this->desktop()['actions']);
    }

    /** @return array<string, mixed> the React Desktop's props */
    private function desktop(): array
    {
        $this->withoutVite();
        $props = [];
        $this->get(self::APP.'/next/desktop')->assertOk()->assertInertia(function (Assert $page) use (&$props) {
            $props = $page->toArray()['props'];
        });

        return $props;
    }
}
