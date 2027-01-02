<?php

namespace Tests\Feature\Owner;

use App\Http\Controllers\UpdateController;
use App\Models\OwnerUser;
use App\Models\Release;
use App\Models\Setting;
use App\Models\Tenant;
use App\Notices\NoticeDisplay;
use App\Permissions\UserManager;
use App\Updates\HealthCheck;
use App\Updates\Releases;
use App\Updates\UpdateProgress;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Feature\Metadata\MetadataTestCase;

class UpdatesTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant->update(['app_version' => '1.0.0']);
        Release::query()->create(['version' => '1.0.0', 'published_at' => now()->subMonth()]);
        config(['zanix.version' => '1.1.0']);
    }

    public function test_a_deployed_release_waits_until_the_team_publishes_it(): void
    {
        $notes = tempnam(sys_get_temp_dir(), 'notes');
        file_put_contents($notes, "## New\n- Faster till");
        $this->artisan('zanix:release:register', ['--notes-file' => $notes, '--url' => 'https://github.com/x/y/releases/v1.1.0'])->assertSuccessful();

        $release = Release::query()->where('version', '1.1.0')->sole();
        $this->assertSame([null, "## New\n- Faster till"], [$release->published_at, $release->notes]);
        $this->assertNull(app(Releases::class)->pendingFor($this->tenant));
        $this->assertNull($this->offer());

        $owner = OwnerUser::factory()->create();
        $owner->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());
        $this->actingAs($owner, 'owner');
        $this->post("http://zanix.test/next/owner/releases/{$release->id}/publish")->assertRedirect();
        $this->assertSame('1.1.0 is published. Customers\' administrators see it at their next page.', session(NoticeDisplay::SESSION_KEY)[0]['title']);
        $this->assertSame($owner->name, $release->refresh()->published_by);
        $this->assertNotNull($release->published_at);

        $pending = app(Releases::class)->pendingFor($this->tenant);
        $this->assertSame(['1.1.0', false], [$pending['release']->version, $pending['mandatory']]);
    }

    public function test_administrators_are_offered_the_update_and_can_choose_later(): void
    {
        Release::query()->create(['version' => '1.1.0', 'notes' => '- **Faster** till', 'published_at' => now(), 'is_mandatory' => true, 'deadline_at' => now()->addWeek()]);

        $offer = $this->offer();
        $this->assertSame('1.1.0', $offer['version']);
        $this->assertStringContainsString('<strong>Faster</strong>', $offer['notesHtml']);
        $this->assertStringStartsWith('This update is required.', $offer['required']);
        $this->post(self::APP.'/zx/update/later')->assertRedirect();
        $this->assertNull($this->offer(), 'Later hides it');
    }

    public function test_only_administrators_are_offered_the_update(): void
    {
        Release::query()->create(['version' => '1.1.0', 'notes' => '- **Faster** till', 'published_at' => now(), 'is_mandatory' => true, 'deadline_at' => now()->addWeek()]);
        $this->actingAs(app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']));

        $this->assertNull($this->offer());
        $this->post(self::APP.'/zx/update');
        $this->assertSame('1.0.0', $this->tenant->fresh()->app_version, 'Only administrators update');
    }

    public function test_updating_takes_a_backup_migrates_and_moves_the_tenant(): void
    {
        Release::query()->create(['version' => '1.1.0', 'published_at' => now()]);

        $this->post(self::APP.'/zx/update')->assertRedirect();

        $tenant = $this->tenant->fresh();
        $this->assertSame('1.1.0', $tenant->app_version);
        $this->assertSame([null, null], [$tenant->updating_since, $tenant->update_step]);
        $backup = DB::connection('central')->table('tenant_backups')->where('tenant_id', $tenant->id)->sole();
        $this->assertSame(['update', $this->admin->email.' → 1.1.0'], [$backup->reason, $backup->made_by]);
        $this->assertSame('1.1.0', $tenant->run(fn () => Setting::get(Setting::APP_VERSION)));
        $this->assertSame('Zanix was updated to 1.1.0.', $this->lastNotice($tenant));
        $this->assertNull(app(Releases::class)->pendingFor($tenant));
    }

    public function test_a_failed_health_check_restores_the_backup_and_keeps_the_old_release(): void
    {
        Release::query()->create(['version' => '1.1.0', 'published_at' => now()]);
        $owner = OwnerUser::factory()->create();
        $this->app->instance(HealthCheck::class, new class extends HealthCheck
        {
            public function check(Tenant $tenant): void
            {
                UpdatesTest::assertSame(UpdateProgress::CHECK, $tenant->fresh()->update_step);
                $tenant->run(fn () => Setting::put('written_after_backup', true));

                throw new RuntimeException('The sign-in page answered 500 after the update.');
            }
        });

        $this->post(self::APP.'/zx/update')->assertRedirect();

        $tenant = $this->tenant->fresh();
        $this->assertSame('1.0.0', $tenant->app_version, 'Still on the old release');
        $this->assertNull($tenant->updating_since, 'Not paused');
        $this->assertNull($tenant->run(fn () => Setting::get('written_after_backup')), 'The backup was put back');
        $this->assertStringContainsString('did not finish', $this->lastNotice($tenant));
        $this->assertStringContainsString('failed', json_decode((string) DB::connection('central')->table('notifications')->where('notifiable_id', $owner->id)->value('data'), true)['title'], 'The team is told');
    }

    public function test_a_tenant_being_updated_sees_a_short_pause(): void
    {
        $this->tenant->update(['updating_since' => now()->toIso8601String(), 'update_target' => '1.1.0']);

        $this->get(self::APP.'/next')->assertStatus(503)->assertSee('Zanix is being updated')->assertSee('1.1.0');

        // The page's own question: how far it is, step by step.
        $ask = fn () => $this->getJson(self::APP.'/'.HealthCheck::SIGN_IN)->assertStatus(503)->json('progress');
        $states = fn (array $progress) => array_column($progress['steps'], 'state');
        $this->assertSame(['waiting', 'now', 'next'], [$ask()['step'], $ask()['steps'][0]['state'], $ask()['steps'][1]['state']]);
        UpdateProgress::at($this->tenant, UpdateProgress::DATA);
        $this->assertSame([45, ['done', 'done', 'now', 'next', 'next'], 'Updating your data'], [$ask()['percent'], $states($ask()), $ask()['message']]);
        $this->travel(20)->seconds();
        $this->assertGreaterThan(55, $ask()['percent'], 'It moves on inside a step');
        $this->travel(10)->minutes();
        $this->assertLessThan(70, $ask()['percent'], 'And waits at its end');
        $this->travelBack();
        UpdateProgress::at($this->tenant, 'a-step-of-a-later-release');
        $this->assertSame(UpdateProgress::SETUP, $ask()['step']);
        $this->tenant->update(['update_target' => null]);
        $this->assertStringContainsString('restoring your data', $ask()['message'], 'The update and putting the backup back both failed');
        $this->tenant->update(['update_target' => '1.1.0', 'update_step' => null]);

        // The health check (signed out) gets through, to a page that answers 200: a redirect would fail it and undo every update.
        $this->app['auth']->forgetGuards();
        $this->withoutVite()->get(self::APP.'/'.HealthCheck::SIGN_IN, [HealthCheck::HEADER => HealthCheck::signature($this->tenant)])->assertOk();
        $this->get(self::APP.'/'.HealthCheck::SIGN_IN, [HealthCheck::HEADER => 'guess'])->assertStatus(503);
        $this->actingAs($this->admin);

        $this->tenant->update(['updating_since' => now()->subHours(2)->toIso8601String()]);
        $this->withoutVite()->get(self::APP.'/next')->assertOk(); // a pause over an hour old no longer blocks

        $this->tenant->update(['updating_since' => now()->toIso8601String()]);
        Sanctum::actingAs($this->admin);
        $this->getJson(self::APP.'/api/v1/doctypes')->assertStatus(503);
    }

    public function test_mandatory_updates_are_applied_after_the_deadline(): void
    {
        Release::query()->create(['version' => '1.1.0', 'published_at' => now()->subWeek(), 'is_mandatory' => true, 'deadline_at' => now()->addDay()]);
        $this->artisan('zanix:updates:apply-mandatory')->assertSuccessful();
        $this->assertSame('1.0.0', $this->tenant->fresh()->app_version, 'Not before the deadline');

        $this->travel(2)->days();
        $this->artisan('zanix:updates:apply-mandatory')->assertSuccessful();
        $this->assertSame('1.1.0', $this->tenant->fresh()->app_version);
    }

    public function test_tenants_on_older_releases_are_mapped_to_their_folder_and_kept(): void
    {
        $root = $this->fakeSite(['20260101-aaa', '20260201-bbb'], current: '20260201-bbb');
        Release::query()->where('version', '1.0.0')->update(['directory' => '20260101-aaa']);
        Release::query()->create(['version' => '1.1.0', 'directory' => '20260201-bbb']);
        $releases = app(Releases::class);

        $releases->writeMap();

        $map = json_decode(file_get_contents($root.'/shared/tenant-versions.json'), true);
        $this->assertSame(['acme.'.config('zanix.domain') => '20260101-aaa'], $map['hosts']);
        $this->assertSame(['20260101-aaa'], $releases->inUse());
        $this->assertFalse($releases->servesHere($this->tenant), 'The test code is neither folder');
        $this->artisan('zanix:release:in-use')->expectsOutput('20260101-aaa')->assertSuccessful();

        $this->tenant->update(['app_version' => '1.1.0']); // updated: current serves it
        $releases->writeMap();
        $this->assertSame([], json_decode(file_get_contents($root.'/shared/tenant-versions.json'), true)['hosts']);
    }

    public function test_on_the_server_a_request_is_recorded_and_run_by_the_minute_task(): void
    {
        $this->fakeSite(['20260101-aaa'], current: '20260101-aaa');
        Release::query()->create(['version' => '1.1.0', 'directory' => '20260201-gone', 'published_at' => now()]);

        $this->tenant->update(['updating_since' => now()->toIso8601String(), 'update_target' => '1.1.0']); // as "Update now" leaves it
        $this->artisan('zanix:updates:run-requested')->assertSuccessful();

        $tenant = $this->tenant->fresh();
        $this->assertSame(['1.0.0', null], [$tenant->app_version, $tenant->updating_since], 'Its code is gone: unpaused, not stuck');
    }

    public function test_the_router_hands_a_tenant_to_its_release_and_serves_its_assets(): void
    {
        $root = $this->fakeSite(['20260101-aaa', '20260201-bbb'], current: '20260201-bbb');
        File::copy(base_path('bootstrap/release-router.php'), $root.'/releases/20260201-bbb/bootstrap/release-router.php');
        file_put_contents($root.'/releases/20260101-aaa/public/index.php', '<?php echo "old release";');
        file_put_contents($root.'/releases/20260101-aaa/public/app.css', 'body{}');
        file_put_contents($root.'/shared/tenant-versions.json', json_encode(['hosts' => ['acme.zanix.test' => '20260101-aaa']]));

        $route = function (string $host, string $uri) use ($root): string {
            $script = '$_SERVER["HTTP_HOST"] = '.var_export($host, true).'; $_SERVER["REQUEST_URI"] = '.var_export($uri, true).';'
                .' echo (require '.var_export($root.'/releases/20260201-bbb/bootstrap/release-router.php', true).') ? "" : "current";';
            $process = new Process([PHP_BINARY, '-r', $script]);
            $process->mustRun();

            return $process->getOutput();
        };

        $this->assertSame('old release', $route('acme.zanix.test', '/admin'));
        $this->assertSame('current', $route('other.zanix.test', '/admin'));
        $this->assertSame('body{}', $route('other.zanix.test', '/r/20260101-aaa/app.css'));
        $this->assertSame('', $route('other.zanix.test', '/r/20260101-aaa/../../../shared/tenant-versions.json'), 'Nothing outside a public folder');
    }

    public function test_skipped_releases_are_all_listed_and_updating_goes_to_the_newest(): void
    {
        Release::query()->create(['version' => '1.0.1', 'notes' => '- Chart names in your language', 'published_at' => now()->subWeek()]);
        Release::query()->create(['version' => '1.1.0', 'notes' => '- A dashboard', 'published_at' => now()]);

        $pending = app(Releases::class)->pendingFor($this->tenant);
        $this->assertSame(['1.1.0', ['1.0.1', '1.1.0']], [$pending['release']->version, $pending['waiting']->pluck('version')->all()]);
        $offer = $this->offer();
        $this->assertSame(['1.1.0', '1.0.0', ['1.0.1', '1.1.0']], [$offer['version'], $offer['current'], $offer['waiting']]);
        $this->assertLessThan(strpos($offer['notesHtml'], 'Chart names in your language'), strpos($offer['notesHtml'], 'A dashboard'), 'Newest first');

        $this->post(self::APP.'/zx/update')->assertRedirect();
        $this->assertSame('1.1.0', $this->tenant->fresh()->app_version, 'Straight to the newest');
        $this->assertNotNull($this->tenant->fresh()->app_version_at);
    }

    public function test_everyone_sees_the_version_and_administrators_can_check_and_update(): void
    {
        $props = $this->versionProps();
        $this->assertSame(['1.0.0', null], [$props['version'], $props['pending']], 'Up to date');
        session()->forget(NoticeDisplay::SESSION_KEY);
        $this->post(self::APP.'/next/zanix-version/check')->assertRedirect();
        $this->assertSame('Zanix is up to date (1.0.0).', session(NoticeDisplay::SESSION_KEY)[0]['title']);

        Release::query()->create(['version' => '1.0.1', 'published_at' => now()->subDay()]);
        Release::query()->create(['version' => '1.1.0', 'notes' => '- A dashboard', 'published_at' => now()]);
        session([UpdateController::LATER => '1.1.0']);
        $pending = $this->versionProps()['pending'];
        $this->assertSame('2 updates waiting', $pending['badge']);
        $this->assertStringContainsString('A dashboard', $pending['notesHtml']);
        $this->assertSame(route('zanix.update', ['subdomain' => 'acme']), $pending['updateUrl'], 'Administrators can update now');
        session()->forget(NoticeDisplay::SESSION_KEY);
        $this->post(self::APP.'/next/zanix-version/check')->assertRedirect();
        $this->assertSame('2 updates are waiting, up to Zanix 1.1.0.', session(NoticeDisplay::SESSION_KEY)[0]['title']);
        $this->assertNull(session(UpdateController::LATER), 'Checking brings the update window back');

        $this->flushSession();
        $this->actingAs(app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']));
        $props = $this->versionProps();
        $this->assertSame('1.0.0', $props['version']);
        $this->assertNull($props['pending']['updateUrl'], 'Only administrators update; the screen asks the others to ask one');
    }

    public function test_the_team_sees_how_many_updates_each_customer_is_behind(): void
    {
        Release::query()->create(['version' => '1.0.1', 'published_at' => now()->subDay()]);
        Release::query()->create(['version' => '1.1.0', 'published_at' => now()]);
        DB::connection('central')->table('tenants')->insert(['id' => 'uptodate-test', 'name' => 'Current Co', 'status' => 'active', 'app_version' => '1.1.0', 'data' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $current = Tenant::query()->findOrFail('uptodate-test'); // a row only: no database is made for it

        tenancy()->end();
        $owner = OwnerUser::factory()->create();
        $owner->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());
        $this->actingAs($owner, 'owner');
        $lines = fn (string $query) => collect($this->withoutVite()->get('http://zanix.test/next/owner/customers'.$query)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Owner/Customers'))->inertiaProps('customers.rows'))->pluck('versionLine', 'name')->sortKeys()->all();

        $this->assertSame(['Acme Trading' => '2 updates waiting (to 1.1.0)', 'Current Co' => 'Up to date'], $lines(''));
        $this->assertSame(['Acme Trading' => '2 updates waiting (to 1.1.0)'], $lines('?behind=1'), 'Only the customers not up to date');
    }

    private function lastNotice(Tenant $tenant): string
    {
        return $tenant->run(fn () => json_decode((string) DB::table('notifications')->latest('created_at')->value('data'), true)['title']);
    }

    /** A site folder as on the server: releases/<dir> with artisan, current, shared/. */
    private function fakeSite(array $directories, string $current): string
    {
        $root = sys_get_temp_dir().'/zanix-site-'.uniqid();
        foreach ($directories as $directory) {
            File::ensureDirectoryExists($root.'/releases/'.$directory.'/public');
            File::ensureDirectoryExists($root.'/releases/'.$directory.'/bootstrap');
            touch($root.'/releases/'.$directory.'/artisan');
        }
        File::ensureDirectoryExists($root.'/shared');
        symlink($root.'/releases/'.$current, $root.'/current');
        config(['zanix.releases_root' => $root]);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($root));

        return $root;
    }

    /** @return array<string, mixed> */
    private function versionProps(): array
    {
        $props = [];
        $this->withoutVite()->get(self::APP.'/next/zanix-version')->assertOk()->assertInertia(function (Assert $page) use (&$props) {
            $props = $page->toArray()['props'];
        });

        return $props;
    }

    /** The update the React shell offers on every screen, if any. */
    private function offer(): ?array
    {
        $offer = null;
        $this->withoutVite()->get(self::APP.'/next')->assertOk()->assertInertia(function (Assert $page) use (&$offer) {
            $offer = $page->toArray()['props']['update'];
        });

        return $offer;
    }
}
