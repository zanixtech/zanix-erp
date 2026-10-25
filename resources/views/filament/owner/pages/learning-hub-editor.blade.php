<x-filament-panels::page>
    <x-filament::section>
        <table class="zx-hub-table">
            <thead><tr><th>{{ __('Page') }}</th>@foreach ($this->languages() as $code => $name)<th>{{ $name }}</th>@endforeach</tr></thead>
            <tbody>
            @foreach ($this->pages() as $page)
                <tr>
                    <td><strong>{{ $page['title'] }}</strong> <span class="zx-muted">{{ $page['slug'] }}</span></td>
                    @foreach ($this->languages() as $code => $name)
                        <td>
                            <button type="button" wire:click="open('{{ $page['slug'] }}', '{{ $code }}')" class="zx-hub-cell is-{{ $code === 'en' ? 'english' : $page['statuses'][$code] }}">
                                {{ $code === 'en' ? __('Video') : ['done' => __('Translated'), 'outdated' => __('Out of date'), 'missing' => __('Missing')][$page['statuses'][$code]] }}
                            </button>
                        </td>
                    @endforeach
                </tr>
            @endforeach
            </tbody>
        </table>
    </x-filament::section>

    @if ($english = $this->english())
        <x-filament::section :heading="$english['title'].' · '.($this->languages()[$locale] ?? $locale)">
            <form wire:submit="save" class="zx-hub-editor">
                @if ($locale !== 'en')
                    <div class="zx-hub-columns">
                        <div><div class="zx-muted">{{ __('English') }}</div><pre class="zx-hub-english">{{ $english['title'] }}

{{ $english['body'] }}</pre></div>
                        <div dir="{{ \App\Models\Language::directionOf($locale) }}">
                            <label>{{ __('Title') }}<input type="text" wire:model="pageTitle"></label>
                            <label>{{ __('Page (Markdown: ## for headings, - for lists, **bold**)') }}<textarea wire:model="body" rows="24"></textarea></label>
                        </div>
                    </div>
                @endif
                <label>{{ __('Video (YouTube or Vimeo link)') }}<input type="url" wire:model="video" placeholder="https://www.youtube.com/watch?v=…">
                    @error('video')<span class="zx-hub-error">{{ $message }}</span>@enderror
                </label>
                <x-filament::button type="submit">{{ __('Save') }}</x-filament::button>
            </form>
        </x-filament::section>
    @endif
</x-filament-panels::page>
