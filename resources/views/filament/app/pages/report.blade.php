<x-filament-panels::page>
    @php(['result' => $result, 'error' => $error] = $this->output())

    <div class="zx-report-filters">{{ $this->form }}</div>

    @if ($error)
        <div class="zx-report-error" role="alert">{{ $error }}</div>
    @elseif ($result)
        @foreach ($result->notes as $note)
            <div class="zx-report-note">{{ $note }}</div>
        @endforeach

        <div class="zx-report" wire:loading.class="is-loading">
            <div class="zx-report-meta">{{ $result->subtitle }}@if ($result->currency) · {{ __('Amounts in :currency', ['currency' => $result->currency]) }}@endif</div>
            <div class="zx-report-scroll">
                <table class="zx-report-table">
                    <thead>
                        <tr>
                            @foreach ($result->columns as $c)
                                <th @class(['zx-num' => ($c['type'] ?? '') === 'currency'])>{{ $c['label'] }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($result->rows as $row)
                            <tr @class(['is-bold' => ! empty($row['_bold'])])>
                                @foreach ($result->columns as $i => $c)
                                    @php($text = \App\Reports\ReportExporter::cell($row, $c, $result))
                                    <td @class(['zx-num' => ($c['type'] ?? '') === 'currency', 'is-negative' => ($c['type'] ?? '') === 'currency' && str_starts_with($text, '-')])
                                        @if ($i === 0 && ! empty($row['_indent'])) style="padding-inline-start: {{ 0.75 + $row['_indent'] * 1.1 }}rem" @endif>
                                        @if (! empty($row['_url']) && $c['key'] === 'voucher')
                                            <a href="{{ $row['_url'] }}" wire:navigate class="zx-report-link">{{ $text }}</a>
                                        @else
                                            {{ $text }}
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @empty
                            <tr><td colspan="{{ count($result->columns) }}" class="zx-report-empty">{{ __('Nothing to show for these filters.') }}</td></tr>
                        @endforelse
                    </tbody>
                    @if ($result->totals)
                        <tfoot>
                            <tr>
                                @foreach ($result->columns as $c)
                                    <td @class(['zx-num' => ($c['type'] ?? '') === 'currency'])>{{ \App\Reports\ReportExporter::cell($result->totals, $c, $result) }}</td>
                                @endforeach
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
        </div>
    @endif
</x-filament-panels::page>
