<?php

namespace Tests\Feature;

use App\Enums\OwnerRole;
use App\Filament\App\Pages\HelpPage;
use App\LearningHub\LearningHub;
use App\Models\OwnerUser;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Metadata\MetadataTestCase;

class LearningHubTest extends MetadataTestCase
{
    public function test_each_language_is_done_out_of_date_or_missing(): void
    {
        $hub = app(LearningHub::class);
        $this->assertSame('missing', $hub->statuses('pos')['ckb']);

        $hub->save('pos', 'ckb', 'خاڵی فرۆشتن', "## سندوق\n\nدەقی پەڕە <script>alert(1)</script>", null, 'Translator');
        $this->assertSame('done', $hub->statuses('pos')['ckb']);
        $page = $hub->page('pos', 'ckb');
        $this->assertSame(['خاڵی فرۆشتن', 'ckb', null], [$page['title'], $page['locale'], $page['note']]);
        $this->assertStringContainsString('<h2>سندوق</h2>', $page['html']);
        $this->assertStringNotContainsString('<script', $page['html'], 'Raw HTML is stripped');

        DB::connection('central')->table('learning_hub_translations')->where(['slug' => 'pos', 'locale' => 'ckb'])->update(['source_hash' => md5('an older English')]);
        $this->assertSame('outdated', $hub->statuses('pos')['ckb']);
        $this->assertStringContainsString('The English page changed', $hub->page('pos', 'ckb')['note']);

        $english = $hub->page('crm', 'ar');
        $this->assertSame(['en', 'This page isn\'t translated yet; here it is in English.'], [$english['locale'], $english['note']]);
    }

    public function test_the_help_button_opens_the_page_of_the_screen(): void
    {
        $this->withoutVite();
        $hub = app(LearningHub::class);
        $this->assertSame(['invoices', 'pos', 'crm', 'stock-basics', 'accounting-basics'], [
            $hub->forScreen('d/sales_invoice/12'), $hub->forScreen('pos'), $hub->forScreen('crm/pipeline'), $hub->forScreen('d/brand/3'), $hub->forScreen('d/account'),
        ]);

        $this->assertSame('invoices', $hub->forScreen('next/d/sales_invoice/12'), 'The React screens have the same pages');
        $this->get('http://acme.zanix.test/next/d/sales_invoice')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('app.helpUrl', HelpPage::urlFor('invoices'))->etc());
        $this->assertSame('http://acme.zanix.test/next/help/invoices', HelpPage::urlFor('invoices'), 'The help button opens the React page');
        $this->get('http://acme.zanix.test/help/invoices')->assertRedirect('/next/help/invoices');
        $this->get('http://acme.zanix.test/next/help/invoices')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Help')
            ->where('page.title', 'Sales and purchase invoices')
            ->where('page.html', fn (string $html) => str_contains($html, 'Paid now'))
            ->where('contents', fn ($contents) => collect($contents)->flatMap(fn ($m) => $m['pages'])->contains(fn ($p) => $p['current'] && $p['url'] === '/next/help/invoices'))
            ->etc());
        $this->get('http://acme.zanix.test/next/help/nope')->assertNotFound();
    }

    public function test_the_team_translates_and_adds_videos_in_the_owner_portal(): void
    {
        $this->withoutVite();
        tenancy()->end();
        $hub = 'http://zanix.test/next/owner/learning-hub';
        $this->actingAs($this->twoFactor(OwnerUser::factory()->create(['role' => OwnerRole::Finance])), 'owner');
        $this->get($hub)->assertForbidden();
        $this->actingAs($this->twoFactor(OwnerUser::factory()->create(['role' => OwnerRole::Support])), 'owner');

        $this->get($hub)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/LearningHub')
            ->where('pages', fn ($pages) => collect($pages)->contains('title', 'Point of sale (POS)')));
        $this->put("{$hub}/pos/en", ['video' => 'https://example.com/clip'])->assertSessionHasErrors(['video']);
        $this->put("{$hub}/pos/en", ['video' => 'https://youtu.be/dQw4w9WgXcQ'])->assertSessionHasNoErrors();
        $this->put("{$hub}/pos/ar", ['title' => 'نقطة البيع', 'body' => 'نص الصفحة'])->assertSessionHasNoErrors();

        $page = app(LearningHub::class)->page('pos', 'ar');
        $this->assertSame(['نقطة البيع', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ'], [$page['title'], $page['video']], 'The English video shows in every language unless one has its own');
        $this->get('http://zanix.test/learn/pos?lang=ar')->assertOk()->assertSee('نقطة البيع')->assertSee('youtube-nocookie.com/embed/dQw4w9WgXcQ', false);
        $this->get('http://zanix.test/learn/pos?lang=ckb')->assertOk()->assertSee('This page isn&#039;t translated yet', false);
    }

    private function twoFactor(OwnerUser $owner): OwnerUser
    {
        $owner->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());

        return $owner;
    }
}
