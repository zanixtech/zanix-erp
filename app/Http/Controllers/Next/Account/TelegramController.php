<?php

namespace App\Http\Controllers\Next\Account;

use App\Frontend\ReactUrl;
use App\Messaging\TelegramBot;
use App\Notices\Notice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Link your Telegram to the Zanix bot to get alerts there (spec §4.7). */
final class TelegramController
{
    private const CODE = 'zanix.telegram_code';

    public function show(Request $request, TelegramBot $bot): Response
    {
        $code = $request->session()->get(self::CODE);

        return Inertia::render('Account/Telegram', [
            'available' => $bot->isAvailable(),
            'linked' => filled($request->user()->telegram_chat_id),
            'code' => $code,
            'botName' => $bot->isAvailable() ? '@'.$bot->username() : null,
            'botUrl' => $code ? $bot->deepLink($code) : null,
            'minutes' => TelegramBot::CODE_MINUTES,
            'connectUrl' => ReactUrl::to('telegram', absolute: false),
        ]);
    }

    public function connect(Request $request, TelegramBot $bot): RedirectResponse
    {
        abort_unless($bot->isAvailable(), 404, __('Telegram alerts aren\'t available yet. Zanix is setting up its Telegram bot.'));
        $request->session()->flash(self::CODE, $bot->linkCode($request->user()));

        return back();
    }

    public function disconnect(Request $request, TelegramBot $bot): RedirectResponse
    {
        $bot->unlink($request->user());
        Notice::success(__('Telegram disconnected. Alerts now only appear in Zanix.'))->send();

        return back();
    }
}
