<x-filament-panels::page>
    <x-filament::section>
        <p>{{ __('Download everything in your Zanix: one ZIP with a CSV file for every kind of record (Excel opens them), the users (without passwords) and all attached files. It is prepared in the background; you get a notification when it is ready. Each export can be downloaded for :days days.', ['days' => \App\Exports\DataExport::KEEP_DAYS]) }}</p>
        <div style="margin-top: 12px"><x-filament::button wire:click="prepare" icon="heroicon-o-arrow-down-tray">{{ __('Prepare an export') }}</x-filament::button></div>
    </x-filament::section>
    @if ($exports = $this->exports())
        <x-filament::section :heading="__('Ready to download')">
            <ul class="zx-export-list">
                @foreach ($exports as $export)
                    <li><a href="{{ $export['url'] }}">{{ $export['name'] }}</a> <span class="zx-muted">{{ $export['made'] }} · {{ $export['size'] }}</span></li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif
</x-filament-panels::page>
