@php($rtl = \App\Models\Language::directionOf(app()->getLocale()) === 'rtl')
<html dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<head>
<style>
    body { font-family: dejavusans; font-size: 8.5pt; color: #1f1a1c; }
    h1 { font-size: 14pt; margin: 0 0 2pt; }
    .sub { color: #5e5457; margin-bottom: 8pt; }
    table { width: 100%; border-collapse: collapse; }
    th { background: #f3f0f1; font-weight: bold; text-align: {{ $rtl ? 'right' : 'left' }}; padding: 4pt; border-bottom: 1px solid #ccc; }
    td { padding: 3pt 4pt; border-bottom: 0.5px solid #e5e1e2; vertical-align: top; }
    .num { text-align: {{ $rtl ? 'left' : 'right' }}; white-space: nowrap; }
    .bold td { font-weight: bold; }
    .total td { font-weight: bold; border-top: 1px solid #1f1a1c; background: #faf8f7; }
    .note { color: #c8102e; margin-bottom: 6pt; }
</style>
</head>
<body>
    <h1>{{ $report->label() }}</h1>
    <div class="sub">{{ $result->subtitle }}@if ($result->currency) · {{ $result->currency }}@endif · {{ __('Printed :date', ['date' => now()->format('Y-m-d H:i')]) }}</div>
    @foreach ($result->notes as $note)<div class="note">{{ $note }}</div>@endforeach
    <table>
        <thead><tr>@foreach ($result->columns as $c)<th class="{{ ($c['type'] ?? '') === 'currency' ? 'num' : '' }}">{{ $c['label'] }}</th>@endforeach</tr></thead>
        <tbody>
        @foreach ($result->rows as $row)
            <tr class="{{ ! empty($row['_bold']) ? 'bold' : '' }}">
                @foreach ($result->columns as $i => $c)
                    <td class="{{ ($c['type'] ?? '') === 'currency' ? 'num' : '' }}" @if ($i === 0 && ! empty($row['_indent'])) style="padding-{{ $rtl ? 'right' : 'left' }}: {{ 4 + $row['_indent'] * 10 }}pt" @endif>{{ $cell($row, $c) }}</td>
                @endforeach
            </tr>
        @endforeach
        @if ($result->totals)
            <tr class="total">@foreach ($result->columns as $c)<td class="{{ ($c['type'] ?? '') === 'currency' ? 'num' : '' }}">{{ $cell($result->totals, $c) }}</td>@endforeach</tr>
        @endif
        </tbody>
    </table>
</body>
</html>
