<x-filament-widgets::widget>
    @php($reminders = $this->reminders())
    @if ($reminders)
        <div class="zx-rate-reminder" role="status">
            <div class="zx-rate-reminder-head">
                <x-filament::icon icon="heroicon-o-currency-dollar" class="zx-rate-reminder-icon" />
                <strong>{{ __('Enter today\'s exchange rates') }}</strong>
            </div>
            <ul>
                @foreach ($reminders as $r)
                    <li>
                        <span>{{ $r['text'] }}</span>
                        <x-filament::button tag="a" :href="$r['url']" size="xs" color="warning">{{ __('Enter today\'s rate') }}</x-filament::button>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</x-filament-widgets::widget>
