<?php

namespace App\Frontend;

use App\Messaging\TelegramBot;
use App\Models\User;
use App\Selling\Approvals;
use App\Updates\Releases;

/** The personal links in the user menu of the React screens (spec §4.7, §4.8, §4.9, §4.13, §6.3). */
final class UserMenu
{
    /** @return list<array{key: string, label: string, url: string}> */
    public static function items(User $user): array
    {
        $tenant = tenant();
        $version = (string) ($tenant?->app_version ?: '—');

        return array_values(array_filter([
            app(TelegramBot::class)->isAvailable() ? ['key' => 'telegram', 'label' => __('Telegram'), 'url' => ReactUrl::to('telegram', absolute: false)] : null,
            ['key' => 'api', 'label' => __('API tokens'), 'url' => ReactUrl::to('api-tokens', absolute: false)],
            app(Approvals::class)->canApprove($user) ? ['key' => 'pin', 'label' => __('Approval PIN'), 'url' => ReactUrl::to('approval-pin', absolute: false)] : null,
            ['key' => 'sessions', 'label' => __('Where you\'re signed in'), 'url' => ReactUrl::to('my-sessions', absolute: false)],
            $tenant ? ['key' => 'version', 'url' => ReactUrl::to('zanix-version', absolute: false), 'label' => app(Releases::class)->pendingFor($tenant)
                ? __('Zanix :version · update waiting', ['version' => $version])
                : __('Zanix :version', ['version' => $version])] : null,
        ]));
    }
}
