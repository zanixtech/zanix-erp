<x-filament-panels::page>
    <div class="zx-device-list">
        @foreach ($this->getOtherSessions() as $session)
            <x-filament::section>
                <div class="zx-device-row">
                    <div>
                        <div class="zx-device-name">{{ $session->device_label }}</div>
                        <div class="zx-device-meta">
                            {{ __('Last active :time', ['time' => $session->last_active_at->diffForHumans()]) }} · {{ $session->ip_address }}
                        </div>
                    </div>
                    <x-filament::button color="danger" wire:click="signOutDevice({{ $session->id }})">
                        {{ __('Sign out this device') }}
                    </x-filament::button>
                </div>
            </x-filament::section>
        @endforeach
    </div>
</x-filament-panels::page>
