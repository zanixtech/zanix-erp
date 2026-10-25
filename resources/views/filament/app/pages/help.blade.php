<x-filament-panels::page>
    @php($page = $this->pageContent())
    <div class="zx-help">
        <article class="zx-help-page" dir="{{ \App\Models\Language::directionOf($page['locale']) }}">
            @if ($page['note'])<p class="zx-help-note">{{ $page['note'] }}</p>@endif
            @if ($page['video'])
                <div class="zx-help-video"><iframe src="{{ $page['video'] }}" title="{{ $page['title'] }}" allow="encrypted-media; picture-in-picture" allowfullscreen loading="lazy"></iframe></div>
            @endif
            <div class="zx-help-body">{!! $page['html'] !!}</div>
            @if ($page['statuses'])
                <p class="zx-help-languages">
                    @foreach ($page['statuses'] as $locale => $status)
                        <span class="zx-help-lang is-{{ $status }}">{{ $this->languageName($locale) }}: {{ ['done' => __('translated'), 'outdated' => __('out of date'), 'missing' => __('not translated yet')][$status] }}</span>
                    @endforeach
                </p>
            @endif
        </article>
        <nav class="zx-help-index">
            @foreach ($this->contents() as $module => $pages)
                <div class="zx-help-module">{{ \App\Models\DocType::moduleLabel($module === 'core' ? 'zanix' : $module) }}</div>
                @foreach ($pages as $item)
                    <a href="{{ \App\Filament\App\Pages\HelpPage::urlFor($item['slug']) }}" @class(['is-current' => $item['slug'] === $page['slug']])>{{ $item['title'] }}</a>
                @endforeach
            @endforeach
        </nav>
    </div>
</x-filament-panels::page>
