<x-filament-panels::page>
    <x-filament::section>
        @if ($demo = $this->demo())
            <p>{{ __('Visitors open the demo from the website (Try demo) and are signed in as the demo user: they can use every document, but not the settings or the demo user\'s own password and devices. It isn\'t reset automatically.') }}</p>
            <p style="margin-top:8px"><strong>{{ __('Address') }}:</strong> <a href="{{ $demo->url('demo') }}" target="_blank" rel="noopener" style="color:var(--primary-600)">{{ $demo->url() }}</a></p>
            <p><strong>{{ __('Last reset') }}:</strong> {{ $this->lastReset() ? \Illuminate\Support\Carbon::parse($this->lastReset())->format('Y-m-d H:i') : __('not recorded') }}</p>
        @else
            <p>{{ __('There is no demo company yet. Make it, and "Try demo" appears on the website.') }}</p>
        @endif
        @if ($this->resetting())<p style="margin-top:8px">{{ __('Resetting now…') }}</p>@endif
    </x-filament::section>
</x-filament-panels::page>
