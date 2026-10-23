<x-filament-panels::page>
    <div class="zx-device-list">
        @foreach ($this->getSessions() as $session)
            <x-filament::section>
                <div class="zx-device-row">
                    <div>
                        <div class="zx-device-name">
                            {{ $session->device_label }}
                            @if ($session->id === $this->getCurrentSessionId())
                                <x-filament::badge color="success" class="zx-inline-badge">{{ __('This device') }}</x-filament::badge>
                            @endif
                        </div>
                        <div class="zx-device-meta">
                            {{ __('Signed in :time', ['time' => $session->created_at->format('Y-m-d H:i')]) }} ·
                            {{ __('Last active :time', ['time' => $session->last_active_at->diffForHumans()]) }} · {{ $session->ip_address }}
                        </div>
                    </div>
                    @if ($session->id !== $this->getCurrentSessionId())
                        <x-filament::button color="gray" wire:click="signOutDevice({{ $session->id }})">
                            {{ __('Sign out') }}
                        </x-filament::button>
                    @endif
                </div>
            </x-filament::section>
        @endforeach
    </div>
</x-filament-panels::page>
