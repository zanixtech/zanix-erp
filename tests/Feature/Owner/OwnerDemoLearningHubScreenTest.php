<?php

namespace Tests\Feature\Owner;

use App\Enums\OwnerRole;
use App\Filament\Owner\Pages\DemoPage;
use App\Filament\Owner\Pages\LearningHubEditor;
use App\Jobs\ResetDemo;
use App\LearningHub\LearningHub;
use App\Models\OwnerUser;
use App\Models\Tenant;
use App\Notices\NoticeDisplay;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Feature\Metadata\MetadataTestCase;

/** Owner portal → Demo (spec §9.1) and Learning Hub (spec §9.2) on React (spec §3). */
class OwnerDemoLearningHubScreenTest extends MetadataTestCase
{
    private const DEMO = 'http://zanix.test/next/owner/demo';

    private const HUB = 'http://zanix.test/next/owner/learning-hub';

    protected function setUp(): void
    {
        parent::setUp();
        tenancy()->end();
        $this->withoutVite();
    }

    public function test_only_the_owner_and_support_open_the_demo_and_the_learning_hub(): void
    {
        $this->signIn(OwnerRole::Finance);
        $this->get(self::DEMO)->assertForbidden()->assertSee('Only the owner and support staff can manage the demo.');
        $this->post(self::DEMO.'/reset')->assertForbidden();
        $this->get(self::HUB)->assertForbidden()->assertSee('Only the owner and support staff can edit the Learning Hub.');
        $this->get(self::HUB.'/pos/ckb')->assertForbidden();
        $this->put(self::HUB.'/pos/ckb', ['body' => 'x'])->assertForbidden();

        $this->signIn(OwnerRole::Support);
        $this->get(self::DEMO)->assertOk();
        $this->get(self::HUB)->assertOk();
    }

    public function test_the_old_addresses_lead_to_the_react_screens(): void
    {
        $this->signIn(OwnerRole::Owner);
        $this->assertSame('http://zanix.test/next/owner/demo', DemoPage::getUrl());
        $this->assertSame('http://zanix.test/next/owner/learning-hub', LearningHubEditor::getUrl());
        $this->get('http://zanix.test/owner/demo')->assertRedirect('/next/owner/demo');
        $this->get('http://zanix.test/owner/learning-hub')->assertRedirect('/next/owner/learning-hub');
    }

    public function test_without_a_demo_the_page_offers_to_make_one_and_a_reset_runs_in_the_background(): void
    {
        Queue::fake();
        $owner = $this->signIn(OwnerRole::Owner);

        $this->get(self::DEMO)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/Demo')
            ->where('demo', null)->where('resetting', false)->where('resetUrl', '/next/owner/demo/reset'));

        $this->from(self::DEMO)->post(self::DEMO.'/reset')->assertRedirect(self::DEMO);
        $this->assertSame(['success', 'Resetting the demo…'], $this->notice());
        Queue::assertPushed(ResetDemo::class, fn ($job) => $job->ownerId === $owner->id);
        $this->assertTrue((bool) Cache::get('zanix.demo.resetting'));

        $this->get(self::DEMO)->assertInertia(fn (Assert $page) => $page->where('resetting', true));
        $this->from(self::DEMO)->post(self::DEMO.'/reset')->assertRedirect(self::DEMO);
        $this->assertSame('warning', $this->notice()[0]);
        Queue::assertPushed(ResetDemo::class, 1);
    }

    public function test_the_demo_page_shows_where_the_demo_is_and_when_it_was_last_reset(): void
    {
        $demo = Tenant::query()->whereKey($this->tenant->id)->sole();
        $demo->domains()->update(['domain' => config('zanix.demo_subdomain')]);
        Cache::put('zanix.demo.reset_at', '2026-03-04 05:06:07');
        $this->signIn(OwnerRole::Support);

        $demo->refresh();
        $this->get(self::DEMO)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/Demo')
            ->where('demo.address', $demo->url())
            ->where('demo.enterUrl', $demo->url('demo'))
            ->where('demo.lastReset', '2026-03-04 05:06'));
    }

    public function test_the_list_shows_every_page_in_every_language(): void
    {
        app(LearningHub::class)->save('pos', 'ckb', 'خاڵی فرۆشتن', 'دەق', null, 'Translator');
        $this->signIn(OwnerRole::Support);

        $this->get(self::HUB)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/LearningHub')
            ->where('languages', fn ($languages) => collect($languages)->pluck('code')->contains('en') && collect($languages)->pluck('code')->contains('ckb'))
            ->where('pages', fn ($pages) => collect($pages)->contains(fn ($p) => $p['slug'] === 'pos'
                && $p['title'] === 'Point of sale (POS)'
                && $p['statuses']['ckb'] === 'done' && $p['statuses']['ar'] === 'missing'
                && $p['urls']['en'] === '/next/owner/learning-hub/pos/en'
                && $p['urls']['ckb'] === '/next/owner/learning-hub/pos/ckb')));
    }

    public function test_a_translation_is_written_beside_the_english_and_a_video_must_be_youtube_or_vimeo(): void
    {
        $owner = $this->signIn(OwnerRole::Support);
        $english = app(LearningHub::class)->english()['pos'];

        $this->get(self::HUB.'/pos/ar')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/LearningHubPage')
            ->where('page.slug', 'pos')->where('page.locale', 'ar')->where('page.dir', 'rtl')->where('page.status', 'missing')
            ->where('page.englishTitle', 'Point of sale (POS)')->where('page.englishBody', $english['body'])
            ->where('values', ['title' => '', 'body' => '', 'video' => ''])
            ->where('saveUrl', '/next/owner/learning-hub/pos/ar')->where('listUrl', '/next/owner/learning-hub'));

        $this->from(self::HUB.'/pos/en')->put(self::HUB.'/pos/en', ['video' => 'https://example.com/clip'])
            ->assertRedirect(self::HUB.'/pos/en')->assertSessionHasErrors(['video' => 'Use a YouTube or Vimeo link.']);
        $this->put(self::HUB.'/pos/en', ['video' => 'not a link'])->assertSessionHasErrors('video');
        $this->put(self::HUB.'/pos/ar', ['title' => str_repeat('x', 201)])->assertSessionHasErrors('title');
        $this->assertSame(0, DB::connection('central')->table('learning_hub_translations')->count());

        $this->put(self::HUB.'/pos/en', ['video' => 'https://youtu.be/dQw4w9WgXcQ'])->assertSessionHasNoErrors()->assertRedirect('/next/owner/learning-hub/pos/en');
        $this->assertSame(['success', 'Saved.'], $this->notice());
        $this->put(self::HUB.'/pos/ar', ['title' => 'نقطة البيع', 'body' => 'نص الصفحة', 'video' => ''])->assertSessionHasNoErrors();

        $row = DB::connection('central')->table('learning_hub_translations')->where(['slug' => 'pos', 'locale' => 'ar'])->first();
        $this->assertSame(['نقطة البيع', 'نص الصفحة', $owner->name], [$row->title, $row->body, $row->updated_by]);
        $this->get(self::HUB.'/pos/ar')->assertInertia(fn (Assert $page) => $page->where('page.status', 'done')
            ->where('values', ['title' => 'نقطة البيع', 'body' => 'نص الصفحة', 'video' => '']));
        $this->get(self::HUB.'/pos/en')->assertInertia(fn (Assert $page) => $page->where('page.status', null)
            ->where('values.video', 'https://youtu.be/dQw4w9WgXcQ'));
    }

    public function test_an_unknown_page_or_language_is_not_found_with_a_reason(): void
    {
        $this->signIn(OwnerRole::Owner);
        $this->get(self::HUB.'/no-such-page/ckb')->assertNotFound();
        $this->get(self::HUB.'/pos/xx')->assertNotFound();
        $this->put(self::HUB.'/no-such-page/ckb', ['body' => 'x'])->assertNotFound();
        $this->assertSame(0, DB::connection('central')->table('learning_hub_translations')->count());

        $this->withoutExceptionHandling();
        foreach (['no-such-page/ckb' => 'There is no Learning Hub page "no-such-page".', 'pos/xx' => '"xx" is not an enabled language.'] as $path => $reason) {
            try {
                $this->get(self::HUB.'/'.$path);
                $this->fail("{$path} should not be found");
            } catch (NotFoundHttpException $e) {
                while ($e->getPrevious()) {
                    $e = $e->getPrevious();
                }
                $this->assertStringStartsWith($reason, $e->getMessage());
            }
        }
    }

    private function signIn(OwnerRole $role): OwnerUser
    {
        $owner = OwnerUser::factory()->create(['role' => $role]);
        $owner->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());
        $this->actingAs($owner, 'owner');

        return $owner;
    }

    /** @return array{0: string, 1: string} the last notice's level and title */
    private function notice(): array
    {
        $notice = collect(session(NoticeDisplay::SESSION_KEY))->last();
        session()->forget(NoticeDisplay::SESSION_KEY);

        return [$notice['level'] ?? '', $notice['title'] ?? ''];
    }
}
