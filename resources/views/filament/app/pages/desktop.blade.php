<x-filament-panels::page>
    @php
        $links = $this->links();
        $actions = $links->actions();
        $shortcuts = $links->shortcuts();
        $modules = $links->modules();
    @endphp

    @if ($actions)
        <div class="zx-desk-actions">
            @foreach ($actions as $action)
                <x-filament::button tag="a" :href="$action['url']" icon="heroicon-m-plus" wire:navigate>{{ $action['label'] }}</x-filament::button>
            @endforeach
        </div>
    @endif

    @if ($shortcuts)
        <section>
            <h2 class="zx-desk-heading">{{ __('Shortcuts') }}</h2>
            <div class="zx-desk-grid">
                @foreach ($shortcuts as $shortcut)
                    <a href="{{ $shortcut['url'] }}" wire:navigate class="zx-desk-tile">
                        <x-filament::icon :icon="$shortcut['icon']" class="zx-desk-tile-icon" />
                        <span class="zx-desk-tile-label">{{ $shortcut['label'] }}</span>
                        <span class="zx-desk-tile-meta">{{ $shortcut['module'] }}</span>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    <section x-data="{ open: null }">
        <h2 class="zx-desk-heading">{{ __('Modules') }}</h2>
        <div class="zx-desk-grid">
            @foreach ($modules as $key => $module)
                <button type="button" class="zx-desk-tile zx-desk-module" x-on:click="open = open === @js($key) ? null : @js($key)"
                    x-bind:class="{ 'is-open': open === @js($key) }" x-bind:aria-expanded="open === @js($key)">
                    <x-filament::icon :icon="$module['icon']" class="zx-desk-tile-icon" />
                    <span class="zx-desk-tile-label">{{ $module['label'] }}</span>
                    <span class="zx-desk-tile-meta">{{ trans_choice(':count item|:count items', count($module['links'])) }}</span>
                </button>
            @endforeach
        </div>
        @foreach ($modules as $key => $module)
            <div x-show="open === @js($key)" x-cloak class="zx-desk-panel">
                <div class="zx-desk-panel-head">
                    <x-filament::icon :icon="$module['icon']" class="zx-desk-panel-icon" />
                    <strong>{{ $module['label'] }}</strong>
                </div>
                <ul class="zx-desk-links">
                    @foreach ($module['links'] as $link)
                        <li><a href="{{ $link['url'] }}" wire:navigate>{{ $link['label'] }}</a></li>
                    @endforeach
                </ul>
            </div>
        @endforeach
    </section>
</x-filament-panels::page>
