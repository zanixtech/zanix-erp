<?php

namespace App\Http\Controllers\Next\Settings;

use App\Frontend\ReactUrl;
use App\Messaging\EmailSettings;
use App\Messaging\TestEmail;
use App\Notices\Notice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Settings → Email: how this company sends email (spec §4.7). Administrators only. */
final class EmailSettingsController
{
    public function show(): Response
    {
        $s = EmailSettings::current();

        return Inertia::render('Settings/Email', [
            'values' => [
                'mode' => $s->mode, 'host' => $s->host ?? '', 'port' => (string) $s->port, 'encryption' => $s->encryption,
                'username' => $s->username ?? '', 'password' => '', 'from_address' => $s->fromAddress ?? '', 'from_name' => $s->fromName ?? '',
            ],
            'hasPassword' => filled($s->password),
            'modes' => collect(EmailSettings::modes())->map(fn ($m, $value) => ['value' => $value] + $m)->values()->all(),
            'encryptions' => collect(EmailSettings::encryptions())->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all(),
            'saveUrl' => ReactUrl::to('settings/email', absolute: false),
            'testUrl' => ReactUrl::to('settings/email/test', absolute: false),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        EmailSettings::saveForm($request->all());
        Notice::success(__('Email settings saved.'))->send();

        return back();
    }

    /** Saves, then sends a test email to the administrator. */
    public function test(Request $request, TestEmail $test): RedirectResponse
    {
        $test->send(EmailSettings::saveForm($request->all()), $request->user()->email)->send();

        return back();
    }
}
