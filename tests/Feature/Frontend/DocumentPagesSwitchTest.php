<?php

namespace Tests\Feature\Frontend;

use App\Desktop\DesktopLinks;
use App\Documents\DocumentUrls;
use App\Filament\App\Pages\Documents\CreateDocument;
use App\Filament\App\Pages\Documents\EditDocument;
use App\Filament\App\Pages\Documents\ListDocuments;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;

/** Documents open on the React screens only (spec §3, end of phase 3); the old addresses still lead there. */
class DocumentPagesSwitchTest extends MetadataTestCase
{
    private const HOST = 'http://acme.zanix.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_the_old_addresses_move_to_the_react_screens_with_their_query(): void
    {
        $this->get(self::HOST.'/d/customer')->assertRedirect('/next/d/customer');
        $this->get(self::HOST.'/d/customer/new?customer_name=Jaff%20Home')->assertRedirect('/next/d/customer/new?customer_name=Jaff%20Home');
        $this->get(self::HOST.'/d/company/'.$this->company->id)->assertRedirect('/next/d/company/'.$this->company->id);
        $this->get(self::HOST.'/d/company/abc')->assertNotFound();
    }

    public function test_every_link_to_a_document_points_to_the_react_screens(): void
    {
        $this->assertSame(self::HOST.'/next/d/customer', ListDocuments::getUrl(['doctype' => 'customer']));
        $this->assertSame(self::HOST.'/next/d/customer/new?customer_name=Jaff', CreateDocument::getUrl(['doctype' => 'customer', 'customer_name' => 'Jaff']));
        $this->assertSame('/next/d/company/7', EditDocument::getUrl(['doctype' => 'company', 'id' => 7], isAbsolute: false));
        $this->assertSame(self::HOST.'/next/d/company/7', DocumentUrls::edit('company', 7));
        $this->assertSame(self::HOST.'/next/d/currency_exchange/new?from_currency=USD', DocumentUrls::create('currency_exchange', ['from_currency' => 'USD']));
        $this->assertSame(self::HOST.'/next/d/item', DocumentUrls::list('item'));
    }

    public function test_saved_desktop_shortcuts_keep_matching(): void
    {
        $this->assertSame('/d/sales_invoice', DesktopLinks::key(self::HOST.'/next/d/sales_invoice'));
        $this->assertSame('/reports/stock-balance', DesktopLinks::key(self::HOST.'/reports/stock-balance'));

        $links = new DesktopLinks($this->admin);
        $this->assertArrayHasKey('/d/sales_invoice', $links->shortcutOptions());
        $this->assertSame(self::HOST.'/next/d/sales_invoice', $links->shortcutOptions()['/d/sales_invoice']['url']);
    }

    public function test_administrators_reach_customize_form_from_the_list(): void
    {
        $this->get(self::HOST.'/next/d/customer')->assertInertia(fn (Assert $page) => $page
            ->where('customizeUrl', '/next/customize-form/customer')
            ->missing('classicUrl')
            ->etc());
    }
}
