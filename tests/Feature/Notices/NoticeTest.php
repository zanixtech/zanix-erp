<?php

namespace Tests\Feature\Notices;

use App\Notices\Notice;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;

/** Messages for people without a UI framework in the business code (spec §3): the screen they are on, or the bell. */
class NoticeTest extends MetadataTestCase
{
    public function test_on_a_react_screen_the_next_page_shows_it_once(): void
    {
        $this->withoutVite();
        $request = Request::create('http://acme.zanix.test/next');
        $request->setRouteResolver(fn () => (new Route('GET', 'next', fn () => null))->name('zanix.next.home'));
        $request->setLaravelSession(app('session.store'));
        $this->app->instance('request', $request);

        Notice::success('Invitation emailed to sara@example.com.')->send();

        $this->get('http://acme.zanix.test/next')->assertInertia(fn (Assert $page) => $page
            ->where('notices', [['level' => 'success', 'title' => 'Invitation emailed to sara@example.com.', 'body' => null, 'persistent' => false, 'links' => []]])->etc());
        $this->get('http://acme.zanix.test/next')->assertInertia(fn (Assert $page) => $page->where('notices', [])->etc());
    }

    public function test_a_kept_notice_reaches_the_bell_in_its_format(): void
    {
        Notice::danger('The email to sara@example.com could not be sent.')->body('The mail server said: no such user.')->persistent()
            ->link('Open', 'http://acme.zanix.test/d/sales_invoice/1')->sendToDatabase($this->admin);

        $data = $this->tenant->run(fn () => $this->admin->notifications()->sole()->data);
        $this->assertSame(['filament', 'danger', 'The email to sara@example.com could not be sent.', 'The mail server said: no such user.'],
            [$data['format'], $data['status'], $data['title'], $data['body']]);
        $this->assertSame(['Open', 'http://acme.zanix.test/d/sales_invoice/1'], [$data['actions'][0]['label'], $data['actions'][0]['url']]);
    }

    public function test_the_bell_lists_kept_notices_newest_first_and_marks_them_read_or_clears_them(): void
    {
        $this->withoutVite();
        Notice::success('Your export is ready.')->link('Download', 'http://acme.zanix.test/next/settings/export')->sendToDatabase($this->admin);
        $this->travel(1)->minutes();
        Notice::danger('The email to sara@example.com could not be sent.')->body('The mail server said: no such user.')->sendToDatabase($this->admin);

        $this->actingAs($this->admin)->get('http://acme.zanix.test/next')->assertInertia(fn (Assert $page) => $page
            ->where('bell.unread', 2)
            ->where('bell.readUrl', '/next/notifications/read')
            ->where('bell.clearUrl', '/next/notifications')
            ->where('bell.items.0.title', 'The email to sara@example.com could not be sent.')
            ->where('bell.items.0.level', 'danger')
            ->where('bell.items.0.body', 'The mail server said: no such user.')
            ->where('bell.items.1.links', [['label' => 'Download', 'url' => 'http://acme.zanix.test/next/settings/export']])
            ->where('bell.items.1.read', false)
            ->etc());

        $this->from('http://acme.zanix.test/next')->post('http://acme.zanix.test/next/notifications/read')->assertRedirect('http://acme.zanix.test/next');
        $this->get('http://acme.zanix.test/next')->assertInertia(fn (Assert $page) => $page->where('bell.unread', 0)->where('bell.items.0.read', true)->etc());

        $this->from('http://acme.zanix.test/next')->delete('http://acme.zanix.test/next/notifications')->assertRedirect('http://acme.zanix.test/next');
        $this->get('http://acme.zanix.test/next')->assertInertia(fn (Assert $page) => $page->where('bell.unread', 0)->where('bell.items', [])->etc());
    }
}
