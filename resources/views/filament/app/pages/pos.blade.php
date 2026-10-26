<x-filament-panels::page>
    @if ($shift = $this->shift())
        <div x-data="zanixPos(@js($this->config()))" x-init="start()" wire:ignore class="zx-pos" :dir="cfg.rtl ? 'rtl' : 'ltr'" @keydown.window="key($event)">
            @include('pos.screen')
        </div>
    @elseif ($this->profiles())
        <div class="zx-pos-open">
            <x-filament::section>
                <form wire:submit="openShift" class="zx-pos-open-form">
                    <label>{{ __('Till') }}
                        <select wire:model="profileId">
                            @foreach ($this->profiles() as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                        </select>
                    </label>
                    <label>{{ __('Cash in the drawer now') }}
                        <input type="text" inputmode="decimal" wire:model="openingCash" placeholder="0">
                    </label>
                    <x-filament::button type="submit">{{ __('Open shift') }}</x-filament::button>
                </form>
            </x-filament::section>
        </div>
    @else
        <x-filament::section>{{ __('There is no POS profile yet. Create one under POS → POS Profile (a till: its warehouse and payment methods).') }}</x-filament::section>
    @endif
</x-filament-panels::page>
