<?php

namespace App\Messaging;

use App\Notices\Notice;
use Illuminate\Support\Str;
use Throwable;

/** "Send a test email to me" on the email settings (spec §4.7): says plainly whether it worked and why not. */
final class TestEmail
{
    public function __construct(private readonly TenantMailer $mailer) {}

    public function send(EmailSettings $settings, string $to): Notice
    {
        try {
            $this->mailer->mailer($settings)->raw(__('This is a test email from Zanix ERP. Your email settings work.'), fn ($m) => $m->to($to)->subject(__('Zanix ERP test email')));
        } catch (EmailNotConfigured $e) {
            return Notice::warning($e->getMessage());
        } catch (Throwable $e) {
            return Notice::danger(__('The test email could not be sent.'))->persistent()
                ->body(__('The mail server said: :reason. Check the server, port, security, user name and password.', ['reason' => Str::limit($e->getMessage(), 300)]));
        }

        return Notice::success(__('Test email sent to :to. Check your inbox (and spam folder).', ['to' => $to]));
    }
}
