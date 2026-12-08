<?php

namespace Tests\Feature\Owner;

use App\Enums\OwnerRole;
use App\Filament\Owner\Resources\Releases\ReleaseResource;
use App\Filament\Owner\Resources\Staff\StaffResource;
use App\Models\OwnerUser;
use App\Models\Release;
use App\Notices\NoticeDisplay;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Metadata\MetadataTestCase;

/** Owner portal → Releases (spec §4.8, §8.5) and Staff (spec §8.7) on React (spec §3). */
class OwnerReleasesStaffScreenTest extends MetadataTestCase
{
    private const RELEASES = 'http://zanix.test/next/owner/releases';

    private const STAFF = 'http://zanix.test/next/owner/staff';

    private Release $old;

    private Release $new;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant->update(['app_version' => '1.0.0']);
        $this->old = Release::query()->create(['version' => '1.0.0', 'directory' => '20260101-100000', 'published_at' => '2026-01-02 09:30:00', 'published_by' => 'Aga',
            'github_url' => 'https://github.com/x/y/releases/v1.0.0']);
        $this->new = Release::query()->create(['version' => '1.1.0', 'directory' => '20260201-100000', 'notes' => "## New\n- **Faster** till <script>x</script>"]);
        tenancy()->end();
        $this->withoutVite();
    }

    public function test_the_release_list_shows_the_newest_first(): void
    {
        $this->signIn(OwnerRole::Owner);
        $this->fakeSite(['20260201-100000']);

        $this->get(self::RELEASES)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/Releases')
            ->has('releases.rows', 2)
            ->where('releases.rows.0.version', '1.1.0')
            ->where('releases.rows.0.published', null)
            ->where('releases.rows.0.customers', 0)
            ->where('releases.rows.0.onServer', true)
            ->where('releases.rows.0.publishQuestion', 'Customers\' administrators are offered 1.1.0 now, as an optional update.')
            ->where('releases.rows.0.editUrl', "/next/owner/releases/{$this->new->id}/edit")
            ->where('releases.rows.0.publishUrl', "/next/owner/releases/{$this->new->id}/publish")
            ->where('releases.rows.1.version', '1.0.0')
            ->where('releases.rows.1.githubUrl', 'https://github.com/x/y/releases/v1.0.0')
            ->where('releases.rows.1.published', '2026-01-02 09:30')
            ->where('releases.rows.1.publishedBy', 'Aga')
            ->where('releases.rows.1.customers', 1)
            ->where('releases.rows.1.onServer', false));

        $this->get(self::RELEASES.'?search=1.1')->assertInertia(fn (Assert $page) => $page->has('releases.rows', 1)->where('releases.rows.0.version', '1.1.0')->where('search', '1.1'));
    }

    public function test_a_mandatory_release_needs_a_deadline_still_to_come_and_an_optional_one_has_none(): void
    {
        $this->signIn(OwnerRole::Owner);
        $url = self::RELEASES."/{$this->new->id}";
        $this->get("{$url}/edit")->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/ReleaseForm')
            ->where('release.version', '1.1.0')->where('release.is_mandatory', false)->where('release.deadline_at', '')
            ->where('saveUrl', "/next/owner/releases/{$this->new->id}")->where('listUrl', '/next/owner/releases')
            ->where('notesHtml', fn (string $html) => str_contains($html, '<strong>Faster</strong>') && str_contains($html, '&lt;script&gt;') && ! str_contains($html, '<script>')));

        $this->from("{$url}/edit")->put($url, ['notes' => 'Faster', 'is_mandatory' => true, 'deadline_at' => ''])->assertSessionHasErrors('deadline_at');
        $this->assertStringStartsWith('A mandatory release needs a deadline.', session('errors')->first('deadline_at'));
        $this->put($url, ['notes' => 'Faster', 'is_mandatory' => true, 'deadline_at' => now()->subHour()->format('Y-m-d\TH:i')])->assertSessionHasErrors('deadline_at');
        $this->assertStringStartsWith('The deadline is in the past.', session('errors')->first('deadline_at'));
        $this->assertFalse($this->new->refresh()->is_mandatory);

        $deadline = now()->addWeek()->startOfMinute();
        $this->put($url, ['notes' => '- Faster till', 'is_mandatory' => true, 'deadline_at' => $deadline->format('Y-m-d\TH:i')])
            ->assertSessionHasNoErrors()->assertRedirect("/next/owner/releases/{$this->new->id}/edit");
        $this->assertSame(['- Faster till', true, $deadline->toDateTimeString()], [$this->new->refresh()->notes, $this->new->is_mandatory, $this->new->deadline_at->toDateTimeString()]);
        $this->get("{$url}/edit")->assertInertia(fn (Assert $page) => $page->where('release.deadline_at', $deadline->format('Y-m-d\TH:i'))
            ->where('notesHtml', fn (string $html) => str_contains($html, '<li>Faster till</li>')));

        $this->put($url, ['notes' => '', 'is_mandatory' => false, 'deadline_at' => $deadline->format('Y-m-d\TH:i')])->assertSessionHasNoErrors();
        $this->assertSame([null, false, null], [$this->new->refresh()->notes, $this->new->is_mandatory, $this->new->deadline_at]);
    }

    public function test_publishing_is_refused_without_the_code_or_a_deadline_and_can_be_undone(): void
    {
        $owner = $this->signIn(OwnerRole::Owner);
        $this->fakeSite(['20260201-100000']);

        // The code of 1.0.0 was removed from the server.
        $this->old->update(['published_at' => null, 'published_by' => null]);
        $this->from(self::RELEASES)->post(self::RELEASES."/{$this->old->id}/publish")->assertRedirect(self::RELEASES);
        $this->assertSame(['danger', 'The code of 1.0.0 is no longer on the server, so it can\'t be published. Publish a newer release.'], $this->notice());
        $this->assertNull($this->old->refresh()->published_at);

        $this->new->update(['is_mandatory' => true]);
        $this->post(self::RELEASES."/{$this->new->id}/publish");
        $this->assertSame(['danger', 'A mandatory release needs a deadline. Edit it and set one, then publish.'], $this->notice());
        $this->assertNull($this->new->refresh()->published_at);

        $this->new->update(['deadline_at' => '2027-01-15 08:00:00']);
        $this->get(self::RELEASES)->assertInertia(fn (Assert $page) => $page->where('releases.rows.0.publishQuestion',
            'Customers\' administrators are offered 1.1.0 now. It is mandatory: anyone who hasn\'t updated by 2027-01-15 08:00 is updated then.'));
        $this->post(self::RELEASES."/{$this->new->id}/publish");
        $this->assertSame(['success', '1.1.0 is published. Customers\' administrators see it at their next page.'], $this->notice());
        $this->assertNotNull($this->new->refresh()->published_at);
        $this->assertSame($owner->name, $this->new->published_by);

        $this->post(self::RELEASES."/{$this->new->id}/unpublish")->assertRedirect();
        $this->assertSame([null, null], [$this->new->refresh()->published_at, $this->new->published_by]);
    }

    public function test_only_the_owner_manages_releases_and_staff(): void
    {
        foreach ([OwnerRole::Support, OwnerRole::Finance] as $role) {
            $this->signIn($role);
            $this->get(self::RELEASES)->assertForbidden()->assertSee('Only the owner can edit and publish releases.');
            $this->get(self::RELEASES."/{$this->new->id}/edit")->assertForbidden();
            $this->put(self::RELEASES."/{$this->new->id}", ['notes' => 'Sneaky', 'is_mandatory' => false])->assertForbidden();
            $this->post(self::RELEASES."/{$this->new->id}/publish")->assertForbidden();
            $this->post(self::RELEASES."/{$this->old->id}/unpublish")->assertForbidden();

            $this->get(self::STAFF)->assertForbidden()->assertSee('Only the owner can manage the portal');
            $this->get(self::STAFF.'/create')->assertForbidden();
            $this->post(self::STAFF, ['name' => 'Sneaky', 'email' => 'sneaky@zanix.test', 'password' => 'long-enough-password', 'role' => 'owner', 'is_active' => true])->assertForbidden();
            $this->put(self::STAFF.'/'.auth('owner')->id(), ['name' => 'Me', 'email' => 'me@zanix.test', 'role' => 'owner', 'is_active' => true])->assertForbidden();
        }
        $this->assertNotSame('Sneaky', $this->new->refresh()->notes);
        $this->assertNull($this->new->published_at);
        $this->assertNotNull($this->old->refresh()->published_at);
        $this->assertFalse(OwnerUser::query()->where('email', 'sneaky@zanix.test')->exists());
    }

    public function test_the_staff_list_and_a_new_staff_member(): void
    {
        $owner = $this->signIn(OwnerRole::Owner);
        $owner->update(['name' => 'Aga', 'email' => 'aga@zanix.test']);
        OwnerUser::factory()->create(['name' => 'Bawan', 'email' => 'bawan@zanix.test', 'role' => OwnerRole::Finance, 'is_active' => false]);

        $this->get(self::STAFF)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/Staff')
            ->where('createUrl', '/next/owner/staff/create')
            ->has('staff', 2)
            ->where('staff.0.name', 'Aga')->where('staff.0.role', 'Owner')->where('staff.0.active', true)
            ->where('staff.1.email', 'bawan@zanix.test')->where('staff.1.role', 'Finance')->where('staff.1.active', false));
        $this->get(self::STAFF.'?search=BAWAN@')->assertInertia(fn (Assert $page) => $page->has('staff', 1)->where('staff.0.name', 'Bawan'));

        $this->get(self::STAFF.'/create')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/StaffForm')
            ->where('member', null)->has('roles', 3)->where('roles.1.label', 'Support: customers and translations, no money')->where('saveUrl', '/next/owner/staff'));

        $this->from(self::STAFF.'/create')->post(self::STAFF, ['name' => '', 'email' => 'bawan@zanix.test', 'password' => 'short', 'role' => 'boss', 'is_active' => true])
            ->assertRedirect('/next/owner/staff/create')->assertSessionHasErrors(['name', 'email', 'password', 'role']);
        $this->assertSame('bawan@zanix.test is already a staff member. Use another email, or edit that staff member.', session('errors')->first('email'));
        $this->assertSame('The password needs at least 12 characters. Choose a longer one.', session('errors')->first('password'));
        $this->post(self::STAFF, ['name' => 'Chra', 'email' => 'chra@zanix.test', 'password' => '', 'role' => 'support', 'is_active' => true])->assertSessionHasErrors('password');

        $this->post(self::STAFF, ['name' => 'Chra', 'email' => 'chra@zanix.test', 'password' => 'a-long-password', 'role' => 'support', 'is_active' => true])
            ->assertSessionHasNoErrors()->assertRedirect('/next/owner/staff');
        $chra = OwnerUser::query()->where('email', 'chra@zanix.test')->sole();
        $this->assertSame([OwnerRole::Support, true], [$chra->role, $chra->is_active]);
        $this->assertTrue(Hash::check('a-long-password', $chra->password));
    }

    public function test_editing_keeps_the_password_when_empty_and_always_keeps_one_active_owner(): void
    {
        $owner = $this->signIn(OwnerRole::Owner);
        $owner->update(['name' => 'Aga']);
        $chra = OwnerUser::factory()->create(['name' => 'Chra', 'email' => 'chra@zanix.test', 'role' => OwnerRole::Support]);
        $url = self::STAFF."/{$chra->id}";

        $this->get("{$url}/edit")->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/StaffForm')
            ->where('member.name', 'Chra')->where('member.role', 'support')->where('member.is_active', true)->missing('member.password')->where('saveUrl', "/next/owner/staff/{$chra->id}"));

        $hash = $chra->password;
        $this->put($url, ['name' => 'Chra K', 'email' => 'chra@zanix.test', 'password' => '', 'role' => 'finance', 'is_active' => false])->assertSessionHasNoErrors()->assertRedirect('/next/owner/staff');
        $this->assertSame(['Chra K', OwnerRole::Finance, false, $hash], [$chra->refresh()->name, $chra->role, $chra->is_active, $chra->password]);
        $this->put($url, ['name' => 'Chra K', 'email' => 'chra@zanix.test', 'password' => 'another-long-one', 'role' => 'finance', 'is_active' => false])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('another-long-one', $chra->refresh()->password));
        // Its own email is not taken.
        $this->put($url, ['name' => 'Chra K', 'email' => $owner->email, 'role' => 'finance', 'is_active' => false])->assertSessionHasErrors('email');

        // The only active owner can't stop being one, nor stop signing in.
        $mine = self::STAFF."/{$owner->id}";
        $this->put($mine, ['name' => 'Aga', 'email' => $owner->email, 'role' => 'owner', 'is_active' => false])
            ->assertSessionHasErrors(['role' => 'Aga is the only active owner. Make someone else an owner first.']);
        $this->assertTrue($owner->refresh()->is_active);
        $this->put($url, ['name' => 'Chra K', 'email' => 'chra@zanix.test', 'role' => 'owner', 'is_active' => true])->assertSessionHasNoErrors();
        $this->put($mine, ['name' => 'Aga', 'email' => $owner->email, 'role' => 'support', 'is_active' => true])->assertSessionHasNoErrors();
        $this->assertSame(OwnerRole::Support, $owner->refresh()->role);
    }

    public function test_the_old_addresses_lead_to_the_react_screens(): void
    {
        $this->signIn(OwnerRole::Owner);

        $this->get('http://zanix.test/owner/releases')->assertRedirect('/next/owner/releases');
        $this->get("http://zanix.test/owner/releases/{$this->new->id}/edit")->assertRedirect("/next/owner/releases/{$this->new->id}/edit");
        $this->get('http://zanix.test/owner/staff')->assertRedirect('/next/owner/staff');
        $this->get('http://zanix.test/owner/staff/create')->assertRedirect('/next/owner/staff/create');
        $this->assertSame('http://zanix.test/next/owner/releases', ReleaseResource::getUrl());
        $this->assertSame("http://zanix.test/next/owner/releases/{$this->new->id}/edit", ReleaseResource::getUrl('edit', ['record' => $this->new]));
        $this->assertSame('http://zanix.test/next/owner/staff/create', StaffResource::getUrl('create'));
    }

    private function signIn(OwnerRole $role): OwnerUser
    {
        $owner = OwnerUser::factory()->create(['role' => $role]);
        $owner->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());
        $this->actingAs($owner, 'owner');

        return $owner;
    }

    /** @return array{0: string, 1: string} the level and title of the last notice, which is then forgotten */
    private function notice(): array
    {
        $notice = collect(session(NoticeDisplay::SESSION_KEY))->last();
        session()->forget(NoticeDisplay::SESSION_KEY);

        return [$notice['level'] ?? '', $notice['title'] ?? ''];
    }

    /** A site folder as on the server, with the code of these releases only. */
    private function fakeSite(array $directories): void
    {
        $root = sys_get_temp_dir().'/zanix-site-'.uniqid();
        File::ensureDirectoryExists($root.'/releases');
        foreach ($directories as $directory) {
            File::ensureDirectoryExists($root.'/releases/'.$directory);
            touch($root.'/releases/'.$directory.'/artisan');
        }
        config(['zanix.releases_root' => $root]);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($root));
    }
}
