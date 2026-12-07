<x-filament-widgets::widget>
    @php($batches = $this->batches())
    @if ($batches)
        <div class="zx-rate-reminder" role="status">
            <div class="zx-rate-reminder-head">
                <x-filament::icon icon="heroicon-o-clock" class="zx-rate-reminder-icon" />
                <strong>{{ __('Batches expiring soon') }}</strong>
            </div>
            <ul>
                @foreach ($batches as $b)
                    <li><span>{{ $b['text'] }}</span></li>
                @endforeach
            </ul>
            <a href="{{ $this->reportUrl() }}" wire:navigate class="zx-coa-link">{{ __('Open Batch Balance') }}</a>
        </div>
    @endif
</x-filament-widgets::widget>
