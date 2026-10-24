<x-filament-panels::page>
    <div class="zx-coa" x-data="zanixChart(@js($this->payload()))" wire:key="coa-{{ $company }}"
         @keydown.backspace.window="if (mode === 'tiles' && ! ['INPUT', 'TEXTAREA'].includes($event.target.tagName)) up()">

        {{-- Toolbar --}}
        <div class="zx-coa-toolbar">
            <div class="zx-coa-modes" role="tablist" aria-label="{{ __('View') }}">
                <button type="button" role="tab" :aria-selected="mode === 'tree'" :class="{ 'is-active': mode === 'tree' }" @click="mode = 'tree'">
                    <x-filament::icon icon="heroicon-o-bars-3-bottom-left" class="zx-coa-icon" /> {{ __('Tree') }}
                </button>
                <button type="button" role="tab" :aria-selected="mode === 'tiles'" :class="{ 'is-active': mode === 'tiles' }" @click="mode = 'tiles'">
                    <x-filament::icon icon="heroicon-o-squares-2x2" class="zx-coa-icon" /> {{ __('Tiles') }}
                </button>
            </div>

            <input type="search" x-model.debounce.150ms="search" class="zx-coa-search" placeholder="{{ __('Search by name or number') }}" aria-label="{{ __('Search accounts') }}">

            @if (count($this->companies()) > 1)
                <select wire:model.live="company" class="zx-coa-select" aria-label="{{ __('Company') }}">
                    @foreach ($this->companies() as $id => $name)
                        <option value="{{ $id }}">{{ $name }}</option>
                    @endforeach
                </select>
            @endif

            <div class="zx-coa-spacer"></div>

            <template x-if="mode === 'tree'">
                <span class="zx-coa-links">
                    <button type="button" class="zx-coa-link" @click="expandAll()">{{ __('Expand all') }}</button>
                    <button type="button" class="zx-coa-link" @click="collapseAll()">{{ __('Collapse all') }}</button>
                </span>
            </template>
            <a href="{{ $this->listUrl() }}" wire:navigate class="zx-coa-link">{{ __('List view') }}</a>
            <template x-if="canCreate">
                <x-filament::button tag="a" icon="heroicon-o-plus" size="sm" x-bind:href="'{{ \App\Filament\App\Pages\Documents\CreateDocument::getUrl(['doctype' => 'account']) }}?company_id={{ $company }}'">
                    {{ __('New account') }}
                </x-filament::button>
            </template>
        </div>

        {{-- Style 1: tree --}}
        <div x-show="mode === 'tree'" class="zx-coa-tree" role="tree" aria-label="{{ __('Chart of Accounts') }}">
            <div class="zx-coa-tree-head">
                <span>{{ __('Account') }}</span><span>{{ __('Type') }}</span><span class="zx-coa-num">{{ __('Balance') }} <span x-text="'(' + @js($this->payload()['currency']) + ')'"></span></span><span></span>
            </div>
            <template x-for="row in treeRows" :key="row.node.id">
                <div class="zx-coa-row" role="treeitem" :aria-expanded="row.node.group ? (matches ? true : !!expanded[row.node.id]) : null"
                     :class="{ 'is-group': row.node.group, 'is-disabled': ! row.node.enabled }"
                     :style="'--depth:' + row.depth">
                    <span class="zx-coa-name" @click="row.node.group ? toggle(row.node) : go(url(row.node))">
                        <span class="zx-coa-chevron" :class="{ 'is-open': matches || expanded[row.node.id], 'is-leaf': ! row.node.group }">
                            <x-filament::icon icon="heroicon-m-chevron-right" class="zx-coa-icon-sm" />
                        </span>
                        <template x-if="row.node.group"><x-filament::icon icon="heroicon-s-folder" class="zx-coa-icon zx-coa-folder" /></template>
                        <template x-if="! row.node.group"><x-filament::icon icon="heroicon-o-document-text" class="zx-coa-icon zx-coa-doc" /></template>
                        <span class="zx-coa-code" x-text="row.node.number"></span>
                        <span class="zx-coa-title" x-text="row.node.name"></span>
                        <span x-show="! row.node.enabled" class="zx-coa-badge" x-text="labels.disabled"></span>
                    </span>
                    <span class="zx-coa-type"><span x-text="row.node.type || labels[row.node.root]"></span></span>
                    <span class="zx-coa-num" :class="{ 'is-negative': row.node.negative }" x-text="row.node.balance"></span>
                    <span class="zx-coa-actions">
                        <a :href="url(row.node)" class="zx-coa-link" x-text="labels.open"></a>
                        <template x-if="row.node.group && canCreate"><a :href="subUrl(row.node)" class="zx-coa-link" x-text="labels.addSub"></a></template>
                    </span>
                </div>
            </template>
            <p x-show="treeRows.length === 0" class="zx-coa-empty" x-text="labels.noResults"></p>
        </div>

        {{-- Style 2: tiles, like folders on a desktop --}}
        <div x-show="mode === 'tiles'" x-cloak class="zx-coa-tiles-wrap">
            <nav class="zx-coa-crumbs" aria-label="{{ __('Breadcrumb') }}">
                <button type="button" @click="folder = null; search = ''" :class="{ 'is-current': ! folder }" x-text="labels.chart"></button>
                <template x-for="c in crumbs" :key="c.id">
                    <span><span class="zx-coa-sep">›</span><button type="button" @click="folder = c.id; search = ''" :class="{ 'is-current': folder === c.id }" x-text="label(c)"></button></span>
                </template>
            </nav>
            <div class="zx-coa-tiles" role="list">
                <template x-for="n in tiles" :key="n.id">
                    <div class="zx-coa-tile" role="listitem" tabindex="0"
                         :class="{ 'is-selected': selected === n.id, 'is-group': n.group, 'is-disabled': ! n.enabled }"
                         @click="clickTile(n)" @dblclick="openTile(n)" @keydown.enter="openTile(n)"
                         :title="label(n) + (n.balance ? ' — ' + n.balance : '')">
                        <span class="zx-coa-tile-icon">
                            <template x-if="n.group"><x-filament::icon icon="heroicon-s-folder" class="zx-coa-folder" /></template>
                            <template x-if="! n.group"><x-filament::icon icon="heroicon-o-document-text" class="zx-coa-doc" /></template>
                        </span>
                        <span class="zx-coa-code" x-text="n.number"></span>
                        <span class="zx-coa-tile-name" x-text="n.name"></span>
                        <span class="zx-coa-tile-balance" :class="{ 'is-negative': n.negative }" x-text="n.balance"></span>
                    </div>
                </template>
            </div>
            <p x-show="tiles.length === 0" class="zx-coa-empty" x-text="search ? labels.noResults : labels.empty"></p>
            <p class="zx-coa-hint">{{ __('Double-click a folder to open it, or an account to see it. Backspace goes back.') }}</p>
        </div>
    </div>
</x-filament-panels::page>
