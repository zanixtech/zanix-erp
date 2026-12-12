<?php

namespace App\Messaging;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * The single Zanix Telegram bot (spec §4.7). Users link their own Telegram
 * with a one-time code shown in Zanix; alerts are then sent to that chat.
 */
class TelegramBot
{
    public const CODE_MINUTES = 15;

    public function isAvailable(): bool
    {
        return filled(config('services.telegram.bot_token')) && filled(config('services.telegram.bot_username'));
    }

    public function username(): ?string
    {
        return config('services.telegram.bot_username');
    }

    /** A fresh code for the signed-in user of the current tenant. */
    public function linkCode(User $user): string
    {
        $code = Str::upper(Str::random(8));

        DB::connection('central')->table('telegram_link_codes')->where(['tenant_id' => tenant('id'), 'user_id' => $user->id])->delete();
        DB::connection('central')->table('telegram_link_codes')->insert([
            'code' => $code,
            'tenant_id' => tenant('id'),
            'user_id' => $user->id,
            'expires_at' => now()->addMinutes(self::CODE_MINUTES),
        ]);

        return $code;
    }

    /** Stops sending this user's alerts to Telegram. */
    public function unlink(User $user): void
    {
        $user->update(['telegram_chat_id' => null]);
    }

    public function deepLink(string $code): string
    {
        return 'https://t.me/'.$this->username().'?start='.$code;
    }

    /**
     * Handles a message to the bot: "/start CODE" or just "CODE" links the chat.
     * Returns the reply to send.
     */
    public function receive(string $chatId, string $text): string
    {
        $code = Str::upper(trim(preg_replace('#^/start\s*#i', '', trim($text))));

        $row = $code === '' ? null : DB::connection('central')->table('telegram_link_codes')
            ->where('code', $code)->where('expires_at', '>', now())->first();

        if (! $row) {
            return __('Send the code shown in Zanix ERP under your menu → Telegram. Codes work for :minutes minutes.', ['minutes' => self::CODE_MINUTES]);
        }

        $tenant = Tenant::query()->find($row->tenant_id);
        $name = $tenant?->run(function () use ($row, $chatId) {
            $user = User::query()->find($row->user_id);
            $user?->update(['telegram_chat_id' => $chatId]);

            return $user?->name;
        });

        DB::connection('central')->table('telegram_link_codes')->where('code', $code)->delete();

        return $name
            ? __('Done. :name, you will get Zanix ERP alerts for :company here.', ['name' => $name, 'company' => $tenant->name])
            : __('This code is no longer valid. Create a new one in Zanix ERP.');
    }

    public function send(string $chatId, string $text): void
    {
        if (! $this->isAvailable()) {
            return;
        }

        Http::timeout(10)->asForm()
            ->post('https://api.telegram.org/bot'.config('services.telegram.bot_token').'/sendMessage', [
                'chat_id' => $chatId,
                'text' => $text,
            ])->throw();
    }
}
