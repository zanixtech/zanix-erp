{{-- Standard print format, generated from the form's metadata (spec §4.6). Trusted code; customers' formats use sandboxed Twig. --}}
@include('print._header')

@foreach ($layout as $block)
    @if ($block['type'] === 'section')
        @php($filled = array_values(array_filter($block['fields'], fn ($f) => ($doc[$f] ?? '') !== '')))
        @continue($filled === []) {{-- an empty section prints nothing, not even its heading --}}
        @if ($block['label'])
            <h2 class="zx-section">{{ $block['label'] }}</h2>
        @endif
        <table class="zx-fields">
            @foreach (array_chunk($filled, 2) as $pair)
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
                            @if ($images)<td class="zx-item-image">@if (! empty($row['image']))<img src="{{ $row['image'] }}" alt="" width="56" height="56" style="width: 15mm; height: 15mm;">@endif</td>@endif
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
