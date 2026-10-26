<x-filament-panels::page>
    @php($pending = $this->pending())
    <x-filament::section>
        <div class="zx-version">
            <div>
                <div class="zx-activity-meta">{{ __('This company runs') }}</div>
                <div class="zx-version-number">{{ __('Zanix :version', ['version' => $this->version()]) }}</div>
                @if ($this->since())
                    <div class="zx-activity-meta">{{ __('Since :date', ['date' => $this->since()]) }}</div>
                @endif
            </div>
            @if ($pending)
                <x-filament::badge color="warning" size="lg">{{ trans_choice(':count update waiting|:count updates waiting', $pending['waiting']->count()) }}</x-filament::badge>
            @else
                <x-filament::badge color="success" size="lg">{{ __('Up to date') }}</x-filament::badge>
            @endif
        </div>
    </x-filament::section>

    @if ($pending)
        <x-filament::section :heading="__('Waiting updates')">
            @if ($pending['mandatory'])
                <p class="zx-update-required">{{ $pending['deadline']
                    ? __('This update is required. If you don\'t update before :date, it is applied automatically then.', ['date' => $pending['deadline']->timezone(config('app.timezone'))->format('Y-m-d H:i')])
                    : __('This update is required.') }}</p>
            @endif
            <p class="zx-activity-meta">{{ $pending['waiting']->count() > 1
                ? __('Updating installs all of them at once and moves you to Zanix :version.', ['version' => $pending['release']->version])
                : __('Updating moves you to Zanix :version.', ['version' => $pending['release']->version]) }}
                {{ __('A full backup is taken first; everyone in your company sees a short "being updated" page for a minute or two.') }}</p>
            <div class="zx-version-notes">
                @include('zanix.release-notes', ['waiting' => $pending['waiting']])
            </div>
            @if (tenant()->updating_since)
                <p><strong>{{ __('The update is running now.') }}</strong></p>
            @elseif ($this->isAdmin())
                <form method="post" action="{{ route('zanix.update', ['subdomain' => tenant()->subdomain()]) }}">@csrf
                    <x-filament::button type="submit" icon="heroicon-o-arrow-down-tray">{{ __('Update now') }}</x-filament::button>
                </form>
            @else
                <p class="zx-activity-meta">{{ __('Ask an administrator of your company to update.') }}</p>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
