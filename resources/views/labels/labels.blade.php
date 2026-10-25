<html dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<head>
<style>
    body { font-family: dejavusans; margin: 0; }
    .name { font-size: 7pt; font-weight: bold; line-height: 1.2; margin-bottom: 1mm; text-align: center; }
    .bars { text-align: center; }
    .code { font-size: 6pt; color: #333; text-align: center; }
    table.sheet { border-collapse: collapse; table-layout: fixed; }
</style>
</head>
<body>
@if ($sheet)
    <table class="sheet">
        @foreach (array_chunk($labels, 3) as $row)
            <tr>
                @foreach ($row as $label)
                    <td style="width: 70mm; height: 37mm; vertical-align: middle; text-align: center; padding: 2mm; overflow: hidden;">
                        <div class="name">{{ \Illuminate\Support\Str::limit($label['name'], 60) }}</div>
                        <div class="bars"><barcode code="{{ $label['barcode'] }}" type="{{ $label['type'] }}" size="0.9" height="0.7" /></div>
                        {{-- EAN-13 prints its digits itself; Code 128 doesn't --}}
                        <div class="code">@if ($label['type'] !== 'EAN13'){{ $label['barcode'] }} · @endif{{ $label['code'] }}</div>
                    </td>
                @endforeach
                @for ($i = count($row); $i < 3; $i++)<td style="width: 70mm; height: 37mm;"></td>@endfor
            </tr>
        @endforeach
    </table>
@else
    @foreach ($labels as $i => $label)
        @if ($i > 0)<pagebreak />@endif
        <div class="name">{{ \Illuminate\Support\Str::limit($label['name'], $width > 40 ? 50 : 34) }}</div>
        <div class="bars"><barcode code="{{ $label['barcode'] }}" type="{{ $label['type'] }}" size="{{ $width > 40 ? '0.7' : '0.5' }}" height="0.55" /></div>
        @if ($label['type'] !== 'EAN13')<div class="code">{{ $label['barcode'] }}</div>@endif
    @endforeach
@endif
</body>
</html>
