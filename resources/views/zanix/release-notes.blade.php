{{-- What's new in each waiting release, newest first (spec §4.8); used by the update popup and the Zanix version page. --}}
@foreach ($waiting->reverse() as $item)
    <div class="zx-update-notes">
        <h3 class="zx-update-version">{{ __('Zanix :version', ['version' => $item->version]) }}@if ($item->published_at) <span style="font-weight:400;opacity:.7">· {{ $item->published_at->toDateString() }}</span>@endif</h3>
        @if (filled($item->notes))
            {!! \Illuminate\Support\Str::markdown($item->notes, ['html_input' => 'escape', 'allow_unsafe_links' => false]) !!}
        @else
            <p>{{ __('Improvements and fixes.') }}</p>
        @endif
    </div>
@endforeach
