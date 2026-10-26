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
                        <span>
                            @if ($r['rate'])
                                {{ __(':company: no :from → :to rate for today, so :rate from :date is being used.', ['company' => $r['company'], 'from' => $r['from'], 'to' => $r['to'], 'rate' => $r['rate'], 'date' => $r['date']]) }}
                            @else
                                {{ __(':company: there is no :from → :to rate yet, so entries in :from can\'t be converted.', ['company' => $r['company'], 'from' => $r['from'], 'to' => $r['to']]) }}
                            @endif
                        </span>
                        <x-filament::button tag="a" :href="$r['url']" size="xs" color="warning">{{ __('Enter today\'s rate') }}</x-filament::button>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</x-filament-widgets::widget>
