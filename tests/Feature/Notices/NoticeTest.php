<?php

namespace Tests\Feature\Notices;

use App\Notices\Notice;
use App\Notices\NoticeDisplay;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;

/** Messages for people without a UI framework in the business code (spec §3): the screen they are on, or the bell. */
class NoticeTest extends MetadataTestCase
{
    public function test_on_a_filament_page_a_notice_is_a_filament_notification(): void
    {
        $mailbox = new class extends NotificationMailbox
        {
            public array $pushed = [];

            public function push(array $notification): void
            {
                $this->pushed[] = $notification;
            }
        };
        $this->app->instance(NotificationMailbox::class, $mailbox);

        Notice::warning('Over budget')->body('Travel is 120% of its budget.')->persistent()->link('Budgets', 'http://acme.zanix.test/d/budget')->send();

        $this->assertCount(1, $mailbox->pushed);
        $this->assertSame(['Over budget', 'Travel is 120% of its budget.', 'warning', 'persistent'],
            [$mailbox->pushed[0]['title'], $mailbox->pushed[0]['body'], $mailbox->pushed[0]['status'], $mailbox->pushed[0]['duration']]);
        $this->assertSame('http://acme.zanix.test/d/budget', $mailbox->pushed[0]['actions'][0]['url']);
        $this->assertNull(session(NoticeDisplay::SESSION_KEY));
    }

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
}
