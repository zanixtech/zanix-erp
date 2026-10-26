<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

#[Signature('zanix:telegram:webhook')]
#[Description('Register the Zanix bot\'s webhook with Telegram (run once after setting TELEGRAM_* in .env)')]
class SetTelegramWebhook extends Command
{
    public function handle(): int
    {
        $token = config('services.telegram.bot_token');
        $secret = config('services.telegram.webhook_secret');

        if (blank($token) || blank($secret)) {
            $this->components->error('Set TELEGRAM_BOT_TOKEN, TELEGRAM_BOT_USERNAME and TELEGRAM_WEBHOOK_SECRET in .env first.');

            return self::FAILURE;
        }

        $url = route('zanix.telegram.webhook');
        $response = Http::asForm()->post("https://api.telegram.org/bot{$token}/setWebhook", [
            'url' => $url, 'secret_token' => $secret, 'allowed_updates' => json_encode(['message']),
        ]);

        if (! $response->json('ok')) {
            $this->components->error('Telegram refused: '.$response->json('description', $response->body()));

            return self::FAILURE;
        }

        $this->components->info("Webhook registered: {$url}");

        return self::SUCCESS;
    }
}
