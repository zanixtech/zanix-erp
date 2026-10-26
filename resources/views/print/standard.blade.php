{{-- Standard print format, generated from the form's metadata (spec §4.6). Trusted code; customers' formats use sandboxed Twig. --}}
<table class="zx-print-header"><tr>
    <td>
        @if ($company['logo'])
            <img src="{{ $company['logo'] }}" alt="" class="zx-print-logo">
        @endif
        <div class="zx-print-company">{{ $company['name'] }}</div>
        @if ($company['tax_id'])
            <div class="zx-muted">{{ __('Tax ID') }}: {{ $company['tax_id'] }}</div>
        @endif
    </td>
    <td class="zx-print-doc">
        <h1>{{ $print['doctype'] }}</h1>
        <div>{{ $doc['name'] ?? $doc['title'] }}</div>
        @if ($doc['is_cancelled'] ?? false)
            <div class="zx-cancelled">{{ __('Cancelled') }}</div>
        @endif
    </td>
</tr></table>

@foreach ($layout as $block)
    @if ($block['type'] === 'section')
        @if ($block['label'])
            <h2 class="zx-section">{{ $block['label'] }}</h2>
        @endif
        <table class="zx-fields">
            @foreach (array_chunk(array_values(array_filter($block['fields'], fn ($f) => ($doc[$f] ?? '') !== '')), 2) as $pair)
                <tr>
                    @foreach ($pair as $field)
                        <td class="zx-label">{{ $labels[$field] ?? $field }}</td>
                        <td>{{ $doc[$field] }}</td>
                    @endforeach
                </tr>
            @endforeach
        </table>
    @else
        @if (! empty($doc[$block['fieldname']]))
            @php($images = collect($doc[$block['fieldname']])->contains(fn ($row) => ! empty($row['image'])))
            <h2 class="zx-section">{{ $block['label'] }}</h2>
            <table class="zx-rows">
                <thead><tr>
                    <th>#</th>
                    @if ($images)<th></th>@endif
                    @foreach ($block['columns'] as $column)
                        <th>{{ $labels[$block['fieldname'].'.'.$column] ?? $column }}</th>
                    @endforeach
                </tr></thead>
                <tbody>
                    @foreach ($doc[$block['fieldname']] as $row)
                        <tr>
                            <td>{{ $row['idx'] }}</td>
                            @if ($images)<td class="zx-item-image">@if (! empty($row['image']))<img src="{{ $row['image'] }}" alt="">@endif</td>@endif
                            @foreach ($block['columns'] as $column)
                                <td>{{ $row[$column] ?? '' }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    @endif
@endforeach

@if (! empty($doc['in_words']))
    <p class="zx-in-words"><span class="zx-muted">{{ __('In words') }}:</span> {{ $doc['in_words'] }}</p>
@endif

<div class="zx-muted">{{ __('Printed on :date by :user', ['date' => $print['date'], 'user' => $print['user'] ?? '']) }}</div>
