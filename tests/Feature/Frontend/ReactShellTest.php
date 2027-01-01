<?php

namespace Tests\Feature\Frontend;

use App\I18n\TranslationScanner;
use App\Security\SecuritySettings;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;

/** The React screens' frame (spec §3): signed in like the ERP panel, with the same sidebar, language and checks. */
class ReactShellTest extends MetadataTestCase
{
    private const HOME = 'http://acme.zanix.test/next';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_the_home_page_has_the_user_the_company_and_the_sidebar(): void
    {
        $this->get(self::HOME)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Home')
            ->where('auth.user.email', $this->admin->email)
            ->where('app.company', $this->tenant->name)
            ->where('locale.code', 'en')
            ->where('locale.dir', 'ltr')
            ->where('strings.Sign out', 'Sign out')
            ->has('sidebar.1', fn (Assert $group) => $group->where('key', 'selling')->where('label', 'Selling')->where('icon', 'shopping-bag')->etc())
        );
        $this->assertSame(['general', ''], [$this->sidebar()[0]['key'], $this->sidebar()[0]['label']], 'The dashboard first, in no module');

        $selling = collect($this->sidebar())->firstWhere('key', 'selling');
        $this->assertContains('/next/d/sales_invoice', array_column($selling['items'], 'url'), 'Document lists open on React, linked by path');
        $this->assertSame('Sales Invoice', collect($selling['items'])->firstWhere('url', '/next/d/sales_invoice')['label']);
    }

    public function test_the_sidebar_follows_the_users_own_order(): void
    {
        $this->admin->forceFill(['sidebar' => ['order' => ['reports', 'stock']]])->save();

        $keys = array_column($this->sidebar(), 'key');
        $this->assertSame(['general', 'stock', 'selling'], array_slice($keys, 0, 3), 'Trade comes first');
        $this->assertLessThan(array_search('accounting', $keys, true), array_search('reports', $keys, true));
    }

    public function test_choosing_a_language_turns_the_screen_right_to_left(): void
    {
        app(TranslationScanner::class)->scan(); // the deploy loads the shipped Kurdish this way
        $this->post(self::HOME.'/language', ['locale' => 'ckb'])->assertRedirect();
        $this->assertSame('ckb', $this->admin->refresh()->locale);

        $this->get(self::HOME)->assertInertia(fn (Assert $page) => $page->where('locale.code', 'ckb')->where('locale.dir', 'rtl')
            ->where('strings.Sign out', 'چوونەدەرەوە')->etc());
        $this->get(self::HOME)->assertSee('dir="rtl"', false);

        $this->post(self::HOME.'/language', ['locale' => 'xx'])->assertSessionHasErrors('locale');
        $this->assertSame('ckb', $this->admin->refresh()->locale, 'A language the company doesn\'t use is refused');
    }

    public function test_a_signed_out_visitor_is_sent_to_sign_in(): void
    {
        Auth::guard('web')->logout();

        $this->get(self::HOME)->assertRedirect('/next/login');
    }

    public function test_someone_who_must_set_up_two_factor_is_sent_to_do_it_first(): void
    {
        (new SecuritySettings(twoFactorForAdmins: true))->save();

        $this->get(self::HOME)->assertRedirect('http://acme.zanix.test/next/profile/two-factor');
    }

    /** @return list<array{key: string, label: string, icon: ?string, items: list<array{label: string, url: string}>}> */
    private function sidebar(): array
    {
        return $this->get(self::HOME)->viewData('page')['props']['sidebar'];
    }
}
