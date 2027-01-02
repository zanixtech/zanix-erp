<?php

namespace Tests\Feature\Platform;

use App\Billing\PlanLimits;
use App\Enums\OwnerRole;
use App\Frontend\Sidebar;
use App\Models\DocType;
use App\Models\OwnerUser;
use App\Models\Plan;
use App\Models\User;
use App\Navigation\Screen;
use App\Navigation\Screens;
use App\Navigation\SidebarLayout;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Metadata\MetadataTestCase;

/** The sidebar (spec §4.13, §8): the screens each person may open, from App\Navigation\Screens, in their own module order. */
class SidebarTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test';

    public function test_modules_come_most_used_first_with_icons_and_everyday_documents_on_top(): void
    {
        $sidebar = $this->sidebar();
        $this->assertSame(['Selling', 'POS', 'Buying', 'Stock', 'Items', 'Accounting', 'CRM', 'Reports', 'Settings and users'], $this->modules($sidebar));
        $this->assertSame(['', 'Trade', 'Trade', 'Trade', 'Trade', 'Trade', 'Business', 'Business', 'Business', ''], array_column($sidebar, 'section'));

        $general = $sidebar[0];
        $this->assertSame(['general', '', null], [$general['key'], $general['label'], $general['icon']], 'The dashboard and the Desktop first, in no module');
        $this->assertSame([['Home', '/next', 'home'], ['All apps', '/next/desktop', 'squares-2x2']],
            array_map(fn (array $item) => [$item['label'], $item['url'], $item['icon']], $general['items']));

        $selling = collect($sidebar)->firstWhere('key', 'selling');
        $this->assertSame('shopping-bag', $selling['icon']);
        $this->assertSame('heroicon-o-shopping-bag', SidebarLayout::icon('selling'));
        $this->assertSeeInOrder(array_column($selling['items'], 'label'), ['Sales Invoice', 'Quotation', 'Sales Order', 'Customer', 'Customer Portal', 'Customer Group']);
        $this->assertContains('/next/portal-users', array_column($selling['items'], 'url'));

        $accounting = collect($sidebar)->firstWhere('key', 'accounting');
        $this->assertSeeInOrder(array_column($accounting['items'], 'label'), ['Payment', 'Journal Entry', 'Cheque', 'Bank Statement', 'Chart of Accounts', 'General Ledger', 'Fiscal Year']);
        $this->assertNotContains('Account', array_column($accounting['items'], 'label'), 'Accounts open from the chart');

        $settings = fn (string $group) => collect(collect($sidebar)->firstWhere('key', 'settings')['items'])->where('group', $group)->pluck('label')->values()->all();
        $this->assertSame(['Users', 'Roles', 'Security Log', 'Security settings'], $settings('Users and permissions'));
        $this->assertSame(['Export all data', 'Email', 'Storage', 'Form labels', 'Naming Series', 'Print Formats', 'Webhooks'],
            $settings('Settings'));
        $this->assertSame('Company', $settings('Setup')[0]);
        $this->assertContains('/next/reports/stock-balance', array_column(collect($sidebar)->firstWhere('key', 'reports')['items'], 'url'));
    }

    public function test_the_open_screen_is_marked_active(): void
    {
        $active = collect($this->sidebar('/next/d/customer'))->pluck('items')->flatten(1)->where('active', true)->pluck('label')->all();

        $this->assertSame(['Customer'], $active);
    }

    public function test_a_list_stays_marked_while_one_of_its_documents_is_open(): void
    {
        $active = collect($this->sidebar('/next/d/customer/new'))->pluck('items')->flatten(1)->where('active', true)->pluck('label')->all();

        $this->assertSame(['Customer'], $active, 'Not Customer Group or Customer Visit');
    }

    public function test_a_long_module_shows_its_everyday_screens_first(): void
    {
        $short = fn (string $module) => collect(collect($this->sidebar())->firstWhere('key', $module)['items'])->whereNotNull('short')->sortBy('short')->pluck('label')->values()->all();

        $this->assertSame(['Sales Invoice', 'Quotation', 'Sales Order', 'Delivery Note', 'Sales Return', 'Customer'], $short('selling'));
        $this->assertSame(['Payment', 'Journal Entry', 'Cheque', 'Bank Statement', 'General Ledger', 'Chart of Accounts'], $short('accounting'));
        $this->assertSame(['Company', 'Users', 'Roles', 'Print Formats'], $short('settings'));
        $this->assertCount(6, $short('reports'));
        $this->assertCount(5, $short('items'));
        $buying = collect($this->sidebar())->firstWhere('key', 'buying')['items'];
        $this->assertCount(count($buying), $short('buying'), 'A short module shows everything');
    }

    public function test_each_user_drags_the_modules_into_their_own_order(): void
    {
        $this->post(self::APP.'/next/dashboard', ['widgets' => [], 'modules' => ['reports', 'stock', 'made_up']])->assertRedirect();

        $this->assertSame(['order' => ['reports', 'stock']], $this->admin->refresh()->sidebar);
        $this->assertSame(['stock', 'selling', 'pos', 'buying', 'items', 'reports', 'accounting', 'crm', 'settings'], SidebarLayout::order($this->admin), 'Trade stays first; in each part, modules not placed keep the standard order after');
        $this->assertSame(['general', 'stock', 'selling', 'pos', 'buying'], array_slice(array_column($this->sidebar(), 'key'), 0, 5));

        $this->delete(self::APP.'/next/dashboard')->assertRedirect();
        $this->assertSame(array_keys(SidebarLayout::MODULES), SidebarLayout::order($this->admin->refresh()), 'Back to the standard order');
    }

    public function test_people_see_only_what_their_roles_allow(): void
    {
        $clerk = $this->clerk(['sales_invoice' => ['read'], 'customer' => ['read', 'write'], 'lead' => ['read']]);
        $this->actingAs($clerk);

        $sidebar = $this->sidebar();
        $this->assertSame(['Selling', 'CRM', 'Reports'], $this->modules($sidebar));
        $this->assertSame(['Sales Invoice', 'Customer', 'Customer Portal'], array_column($sidebar[1]['items'], 'label'));
        $this->assertSame(['Pipeline', 'Lead'], array_column($sidebar[2]['items'], 'label'));
        $this->assertNull(Screens::appPage('data_export', $clerk), 'Settings are for administrators');
        $this->assertNull(Screens::appPage('pos', $clerk), 'The till needs sales invoices and shifts to create');
        $this->assertNotNull(Screens::appPage('data_export', $this->admin));

        $this->flushSession(); // a new person signs in
        $this->actingAs($nobody = $this->clerk([]));
        $this->assertSame(['general'], array_column($this->sidebar(), 'key'), 'Only Home and All apps');
        $this->assertSame([], array_values(array_filter(Screens::app($nobody), fn (Screen $s) => $s->module !== null)));
    }

    public function test_links_keep_the_address_the_page_was_opened_on(): void
    {
        // Opened on another port (a local server), a link by path stays there and the screens change in place.
        $this->withoutVite()->get('http://acme.zanix.test:8124/next/desktop')->assertOk()->assertInertia(function (Assert $page) {
            $general = $page->toArray()['props']['sidebar'][0]['items'];
            $this->assertSame([['/next', false], ['/next/desktop', true]], array_map(fn (array $item) => [$item['url'], $item['active']], $general));
        });

        $this->assertSame('/next/d/lead?status=Open', Sidebar::link('http://acme.zanix.test/next/d/lead?status=Open', 'http://acme.zanix.test/next'));
        $this->assertSame('http://zanix.test/learn', Sidebar::link('http://zanix.test/learn', 'http://acme.zanix.test/next'), 'Another site keeps its full address');
    }

    public function test_a_cashier_who_approves_gets_the_till_and_the_offline_sales(): void
    {
        $this->actingAs($this->clerk(['sales_invoice' => ['create'], 'pos_shift' => ['create']], approver: true));

        $pos = collect($this->sidebar())->firstWhere('key', 'pos');
        $this->assertSame(['Point of Sale', 'POS Shift', 'Offline Sales to Review'], array_column($pos['items'], 'label'));
        $this->assertSame('/next/pos', $pos['items'][0]['url']);
    }

    public function test_modules_outside_the_plan_leave_the_sidebar(): void
    {
        $plan = Plan::query()->create(['name' => 'Small', 'monthly_price' => 10, 'yearly_price' => 100, 'storage_mb' => 1024, 'modules' => ['stock', 'selling', 'buying']]);
        $this->tenant->forceFill(['plan_id' => $plan->id])->save();
        app(PlanLimits::class)->forget();

        $this->assertSame(['Selling', 'Buying', 'Stock', 'Items', 'Accounting', 'Reports', 'Settings and users'], $this->modules($this->sidebar()));
        $this->assertNull(Screens::appPage('crm_pipeline', $this->admin));
        $this->assertNull(Screens::appPage('pos_holds', $this->admin));
    }

    public function test_the_owner_portal_shows_each_role_its_screens(): void
    {
        tenancy()->end();
        $expected = [
            'owner' => ['Dashboard', 'Demo', 'Learning Hub', 'Number words', 'Translations', 'Customers', 'Payments', 'Plans', 'Backups', 'Releases', 'Staff'],
            'support' => ['Dashboard', 'Demo', 'Learning Hub', 'Number words', 'Translations', 'Customers'],
            'finance' => ['Dashboard', 'Customers', 'Payments', 'Plans'],
        ];

        foreach (OwnerRole::cases() as $role) {
            $owner = OwnerUser::factory()->create(['role' => $role]);
            $owner->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());
            $this->actingAs($owner, 'owner');

            $sidebar = [];
            $this->withoutVite()->get('http://zanix.test/next/owner/customers')->assertOk()->assertInertia(function (Assert $page) use (&$sidebar) {
                $sidebar = $page->toArray()['props']['sidebar'];
            });

            $this->assertCount(1, $sidebar, 'One list, no modules');
            $this->assertSame($expected[$role->value], array_column($sidebar[0]['items'], 'label'), $role->value);
            $customers = collect($sidebar[0]['items'])->firstWhere('label', 'Customers');
            $this->assertSame(['/next/owner/customers', 'building-office-2', true], [$customers['url'], $customers['icon'], $customers['active']]);
        }
    }

    /** @param  array<string, list<string>>  $permissions  doc type => permissions */
    private function clerk(array $permissions, bool $approver = false): User
    {
        static $n = 0;
        $n++;
        $clerk = app(UserManager::class)->create(['name' => "Clerk {$n}", 'email' => "clerk{$n}@acme.test", 'password' => 'secret-secret-1']);
        $roles = app(RoleManager::class);
        $role = $roles->create("Clerk role {$n}");
        $roles->setPermissions($role, collect($permissions)->mapWithKeys(fn ($p, $name) => [DocType::named($name)->id => $p])->all());
        if ($approver) {
            $roles->setControls($role, null, true);
        }
        app(UserManager::class)->setRoles($clerk, [$role->id]);

        return $clerk->refresh();
    }

    /** @return list<string> the sidebar's module labels, top to bottom */
    private function modules(array $sidebar): array
    {
        return array_values(array_filter(array_column($sidebar, 'label')));
    }

    /** @return list<array<string, mixed>> the React shell's sidebar */
    private function sidebar(string $path = '/next'): array
    {
        $sidebar = [];
        $this->withoutVite()->get(self::APP.$path)->assertOk()->assertInertia(function (Assert $page) use (&$sidebar) {
            $sidebar = $page->toArray()['props']['sidebar'];
        });

        return $sidebar;
    }

    /** @param  list<string>  $labels */
    private function assertSeeInOrder(array $labels, array $texts): void
    {
        $at = -1;
        foreach ($texts as $text) {
            $found = array_search($text, $labels, true);
            $this->assertNotFalse($found, "Missing: {$text}");
            $this->assertGreaterThan($at, $found, "Out of order: {$text}");
            $at = $found;
        }
    }
}
