<?php

namespace App\Messaging;

use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;

/**
 * Sends email for the current company (spec §4.7): its own SMTP account, or
 * Zanix's mail only when the company chose it. Throws EmailNotConfigured
 * otherwise; nothing is sent from another account behind its back.
 */
class TenantMailer
{
    public function mailer(?EmailSettings $settings = null): Mailer
    {
        $settings ??= EmailSettings::current();

        if (! $settings->isConfigured()) {
            throw new EmailNotConfigured;
        }

        if ($settings->mode === EmailSettings::PLATFORM) {
            return Mail::mailer(config('mail.default'));
        }

        $mailer = Mail::build([
            'transport' => 'smtp',
            'scheme' => $settings->encryption === 'ssl' ? 'smtps' : 'smtp',
            'host' => $settings->host,
            'port' => $settings->port,
            'username' => $settings->username,
            'password' => $settings->password,
            'timeout' => 20,
        ]);
        $mailer->alwaysFrom($settings->fromAddress, $settings->fromName);

        return $mailer;
    }

    public function send(Mailable $mail, ?EmailSettings $settings = null): void
    {
        $this->mailer($settings)->send($mail);
    }
}
