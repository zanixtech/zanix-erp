<?php

namespace App\Http\Controllers;

use App\Messaging\TelegramBot;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Messages sent to the Zanix bot (spec §4.7). Telegram signs each call with
 * the secret token given when the webhook was registered.
 */
class TelegramWebhookController
{
    public function __invoke(Request $request, TelegramBot $bot): Response
    {
        $secret = (string) config('services.telegram.webhook_secret');
        abort_unless($secret !== '' && hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token')), 403);

        $chatId = data_get($request->input(), 'message.chat.id');
        $text = (string) data_get($request->input(), 'message.text', '');

        if ($chatId !== null) {
            $bot->send((string) $chatId, $bot->receive((string) $chatId, $text));
        }

        return response()->noContent();
    }
}
