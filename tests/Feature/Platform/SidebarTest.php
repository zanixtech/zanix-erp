<?php

namespace Tests\Feature\Platform;

use App\Livewire\ArrangeSidebar;
use App\Navigation\SidebarLayout;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Tests\Feature\Metadata\MetadataTestCase;

class SidebarTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test';

    public function test_modules_come_most_used_first_with_icons_and_everyday_documents_on_top(): void
    {
        $this->assertSame(['Selling', 'POS', 'Stock', 'Buying', 'Accounting', 'CRM', 'Reports', 'Setup', 'Settings', 'Users and permissions'], $this->sidebarModules());
        $selling = collect($this->sidebar())->firstWhere('key', 'selling');
        $this->assertSeeInOrder(array_column($selling['items'], 'label'), ['Sales Invoice', 'Quotation', 'Sales Order', 'Customer', 'Customer Group']);
        $this->assertSame('heroicon-o-shopping-bag', SidebarLayout::groups($this->admin)['selling']->getIcon());
    }

    public function test_each_user_drags_the_modules_into_their_own_order(): void
    {
        Livewire::test(ArrangeSidebar::class)->dispatch(ArrangeSidebar::EVENT)->assertActionMounted('arrange'); // the sidebar button opens it
        Livewire::test(ArrangeSidebar::class)
            ->callAction('arrange', ['modules' => [['key' => 'accounting'], ['key' => 'stock'], ['key' => 'made_up']]]);

        $this->assertSame(['order' => ['accounting', 'stock']], $this->admin->refresh()->sidebar);
        $this->assertSame(['accounting', 'stock', 'selling', 'pos'], array_slice(SidebarLayout::order($this->admin), 0, 4), 'Modules not placed keep the standard order after');
        $this->assertSame(['Accounting', 'Stock', 'Selling', 'POS'], array_slice($this->sidebarModules(), 0, 4));

        $this->admin->forceFill(['sidebar' => null])->save();
        $this->assertSame(array_keys(SidebarLayout::MODULES), SidebarLayout::order($this->admin->refresh()), 'Back to the standard order');
    }

    public function test_groups_are_registered_once_per_request_with_their_icons(): void
    {
        $this->withoutVite()->get(self::APP.'/next')->assertOk();

        $groups = collect(Filament::getPanel('app')->getNavigationGroups());
        $this->assertTrue($groups->every(fn ($group) => $group instanceof NavigationGroup && filled($group->getIcon())));
    }

    /** @return list<string> the sidebar's module labels, top to bottom */
    private function sidebarModules(): array
    {
        return array_values(array_filter(array_column($this->sidebar(), 'label')));
    }

    /** @return list<array<string, mixed>> the React shell's sidebar */
    private function sidebar(): array
    {
        $sidebar = [];
        $this->withoutVite()->get(self::APP.'/next')->assertOk()->assertInertia(function (Assert $page) use (&$sidebar) {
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
