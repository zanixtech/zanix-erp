{{-- Activity log at the bottom of a document (spec §4.5). --}}
<x-filament::section :heading="__('Activity')" icon="heroicon-o-clock" collapsible>
    @if ($activities->isEmpty())
        <p class="zx-activity-meta">{{ __('No activity yet.') }}</p>
    @else
        <ol class="zx-activity">
            @foreach ($activities as $activity)
                @php($lines = $presenter->lines($activity))
                <li class="zx-activity-item">
                    <div class="zx-activity-main">
                        <span>{{ $lines[0] }}</span>
                        <time class="zx-activity-meta" datetime="{{ $activity->created_at->toIso8601String() }}" title="{{ $activity->created_at->format('Y-m-d H:i:s') }}">
                            {{ $activity->created_at->diffForHumans() }}
                        </time>
                    </div>
                    @if (count($lines) > 1)
                        <ul class="zx-activity-changes">
                            @foreach (array_slice($lines, 1) as $line)
                                <li>{{ $line }}</li>
                            @endforeach
                        </ul>
                    @endif
                </li>
            @endforeach
        </ol>
        @if ($hasMore)
            <x-filament::link tag="button" wire:click="showMoreActivity" class="zx-activity-more">{{ __('Show older activity') }}</x-filament::link>
        @endif
    @endif
</x-filament::section>
