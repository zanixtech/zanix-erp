<?php

namespace Tests\Feature\Frontend;

use App\Filament\App\Pages\ChartOfAccountsPage;
use App\Metadata\DocumentService;
use App\Permissions\UserManager;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Accounting\AccountingTestCase;

/** The chart of accounts on the React screens (spec §5.3); the Filament page is switched off. */
class ChartOfAccountsScreenTest extends AccountingTestCase
{
    private const APP = 'http://acme.zanix.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_it_shows_the_tree_with_balances_rolled_up(): void
    {
        app(DocumentService::class)->submit($this->journal([['5300', '1500000', '0'], ['1110', '0', '1500000']]), $this->admin);

        $props = $this->props(self::APP.'/next/accounting/chart-of-accounts');

        $this->assertSame((string) $this->company->id, $props['company']);
        $this->assertCount(53, $props['nodes']);
        $nodes = collect($props['nodes'])->keyBy('number');
        $this->assertStringContainsString('1,500,000', $nodes['5000']['balance']);
        $this->assertSame($this->account('1100')->id, $nodes['1110']['parent']);
        $this->assertTrue($props['canCreate']);
        $this->assertStringContainsString('/next/d/account/new', $props['newUrl']);
        $this->assertStringContainsString('company_id='.$this->company->id, $props['newUrl']);
        $this->assertSame('Expense', $props['rootLabels']['Expense']);
    }

    public function test_people_who_cannot_read_accounts_are_refused(): void
    {
        $this->actingAs(app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']));

        $this->get(self::APP.'/next/accounting/chart-of-accounts')->assertForbidden();
    }

    public function test_the_old_address_leads_to_the_react_screen(): void
    {
        $this->get(self::APP.'/accounting/chart-of-accounts')->assertRedirect('/next/accounting/chart-of-accounts');
        $this->assertSame(self::APP.'/next/accounting/chart-of-accounts', ChartOfAccountsPage::getUrl());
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
