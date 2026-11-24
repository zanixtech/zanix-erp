{{-- Beside a sales or purchase document: status, amounts with every discount, details, and when and by whom. --}}
<div class="zx-summary">
    <x-filament::section :heading="__('Status')" compact>
        <div class="zx-summary-badges">
            @foreach ($summary['status'] as $badge)
                <x-filament::badge :color="$badge['color']">{{ $badge['label'] }}</x-filament::badge>
            @endforeach
        </div>
    </x-filament::section>

    <x-filament::section :heading="__('Amounts')" compact>
        <dl class="zx-summary-list">
            @foreach ($summary['amounts'] as $line)
                <div @class(['zx-summary-row', 'is-strong' => $line['strong'] ?? false])>
                    <dt>{{ $line['label'] }}</dt>
                    <dd @class(['zx-summary-num', 'is-'.($line['color'] ?? '') => isset($line['color'])])>{{ $line['value'] }}</dd>
                </div>
            @endforeach
        </dl>
    </x-filament::section>

    <x-filament::section :heading="__('Details')" compact>
        <dl class="zx-summary-list">
            @foreach ($summary['details'] as $line)
                <div @class(['zx-summary-row', 'is-stacked' => isset($line['sub'])])>
                    <dt>{{ $line['label'] }}</dt>
                    <dd>
                        @if (! empty($line['url']))
                            <a href="{{ $line['url'] }}" wire:navigate class="zx-summary-link" dir="ltr">{{ $line['value'] }}</a>
                        @else
                            {{ $line['value'] }}
                        @endif
                        @isset($line['sub'])
                            <span class="zx-activity-meta zx-summary-sub">{{ $line['sub'] }}</span>
                        @endisset
                    </dd>
                </div>
            @endforeach
        </dl>
    </x-filament::section>

    <x-filament::section :heading="__('Timestamps')" compact>
        <ol class="zx-summary-timeline">
            @foreach ($summary['timeline'] as $step)
                <li>
                    <span class="zx-summary-step">{{ $step['label'] }}</span>
                    <span class="zx-activity-meta" dir="ltr">{{ $step['when'] }}</span>
                    @if ($step['who'])
                        <span class="zx-activity-meta">{{ __('by :name', ['name' => $step['who']]) }}</span>
                    @endif
                </li>
            @endforeach
        </ol>
    </x-filament::section>
</div>
