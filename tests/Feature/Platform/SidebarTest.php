<?php

namespace Tests\Feature\Platform;

use App\Livewire\ArrangeSidebar;
use App\Navigation\SidebarLayout;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Livewire\Livewire;
use Tests\Feature\Metadata\MetadataTestCase;

class SidebarTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test';

    public function test_modules_come_most_used_first_with_icons_and_everyday_documents_on_top(): void
    {
        $html = $this->get(self::APP.'/settings/naming-series')->assertOk()->getContent();

        $this->assertSame(['Selling', 'POS', 'Stock', 'Buying', 'Accounting', 'CRM', 'Reports', 'Setup', 'Settings', 'Users and permissions'], $this->sidebarModules($html));
        $this->assertStringContainsString('Arrange sidebar', $html);
        $this->assertSeeInOrder($html, ['Sales Invoice', 'Quotation', 'Sales Order', 'Customer', 'Customer Group']);
        $this->assertSame('heroicon-o-shopping-bag', SidebarLayout::groups($this->admin)['selling']->getIcon());
    }

    public function test_each_user_drags_the_modules_into_their_own_order(): void
    {
        Livewire::test(ArrangeSidebar::class)->dispatch(ArrangeSidebar::EVENT)->assertActionMounted('arrange'); // the sidebar button opens it
        Livewire::test(ArrangeSidebar::class)
            ->callAction('arrange', ['modules' => [['key' => 'accounting'], ['key' => 'stock'], ['key' => 'made_up']]]);

        $this->assertSame(['order' => ['accounting', 'stock']], $this->admin->refresh()->sidebar);
        $this->assertSame(['accounting', 'stock', 'selling', 'pos'], array_slice(SidebarLayout::order($this->admin), 0, 4), 'Modules not placed keep the standard order after');
        $this->assertSame(['Accounting', 'Stock', 'Selling', 'POS'], array_slice($this->sidebarModules($this->get(self::APP.'/settings/naming-series')->getContent()), 0, 4));

        $this->admin->forceFill(['sidebar' => null])->save();
        $this->assertSame(array_keys(SidebarLayout::MODULES), SidebarLayout::order($this->admin->refresh()), 'Back to the standard order');
    }

    public function test_groups_are_registered_once_per_request_with_their_icons(): void
    {
        $this->get(self::APP.'/settings/naming-series')->assertOk();

        $groups = collect(Filament::getPanel('app')->getNavigationGroups());
        $this->assertTrue($groups->every(fn ($group) => $group instanceof NavigationGroup && filled($group->getIcon())));
    }

    /** @return list<string> the sidebar's module labels, top to bottom */
    private function sidebarModules(string $html): array
    {
        preg_match_all('/data-group-label="([^"]+)"/', $html, $m);

        return array_map('html_entity_decode', $m[1]);
    }

    private function assertSeeInOrder(string $html, array $texts): void
    {
        $at = 0;
        foreach ($texts as $text) {
            $found = strpos($html, '>'.$text.'<', $at) ?: strpos($html, $text, $at);
            $this->assertNotFalse($found, "{$text} after position {$at}");
            $at = $found + 1;
        }
    }
}
