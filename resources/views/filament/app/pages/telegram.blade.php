<x-filament-panels::page>
    <x-filament::section>
        @if (! $this->bot()->isAvailable())
            <p>{{ __('Telegram alerts aren\'t available yet. Zanix is setting up its Telegram bot.') }}</p>
        @elseif ($code)
            <div class="zx-telegram-steps">
                <p>{{ __('1. Open the Zanix bot in Telegram:') }}
                    <x-filament::link :href="$this->bot()->deepLink($code)" target="_blank">{{ '@'.$this->bot()->username() }}</x-filament::link>
                </p>
                <p>{{ __('2. Press Start. If Telegram doesn\'t send it for you, send this code:') }}</p>
                <p class="zx-telegram-code">{{ $code }}</p>
                <p class="zx-activity-meta">{{ __('The code works for :minutes minutes. Reload this page after linking.', ['minutes' => \App\Messaging\TelegramBot::CODE_MINUTES]) }}</p>
            </div>
        @elseif ($this->isLinked())
            <p>{{ __('Your Telegram is connected. Security alerts (like a sign-in from a new device) are also sent there.') }}</p>
        @else
            <p>{{ __('Get alerts, like a sign-in from a new device, in Telegram too. Click "Connect Telegram" to get a code.') }}</p>
        @endif
    </x-filament::section>
</x-filament-panels::page>
