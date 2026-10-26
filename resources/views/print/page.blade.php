<!DOCTYPE html>
<html lang="{{ $context['print']['language'] }}" dir="{{ $context['print']['direction'] }}">
<head>
    <meta charset="utf-8">
    <title>{{ $context['print']['doctype'] }} {{ $context['doc']['title'] }}</title>
    @php([$start, $end] = $context['print']['direction'] === 'rtl' ? ['right', 'left'] : ['left', 'right']) {{-- mPDF doesn't know start/end --}}
    <style>
        {{-- Paper size for the browser's print dialog; mPDF takes it from its own settings and
             misreads this rule (it produced 172 pages), so the PDF gets none. --}}
        @unless ($forPdf)
            @page { size: {{ $paper === '80mm' ? '80mm auto' : $paper }}; margin: 12mm; }
        @endunless
        body { font-family: 'Noto Sans Arabic', 'DejaVu Sans', 'Inter', sans-serif; font-size: 10.5pt; color: #1C1517; margin: 0; }
        table.zx-print-header { width: 100%; border-collapse: collapse; border-bottom: 2px solid #C8102E; margin-bottom: 10pt; }
        table.zx-print-header td { vertical-align: bottom; padding-bottom: 6pt; }
        .zx-print-company { font-size: 14pt; font-weight: bold; }
        .zx-print-logo { max-height: 18mm; max-width: 60mm; margin-bottom: 3pt; }
        .zx-print-doc { text-align: {{ $end }}; }
        .zx-print-doc h1 { font-size: 15pt; margin: 0; }
        .zx-muted { color: #5E5457; font-size: 9pt; }
        .zx-cancelled { color: #C8102E; font-weight: bold; border: 2px solid #C8102E; padding: 2pt 6pt; display: inline-block; margin-top: 4pt; }
        table.zx-fields { width: 100%; border-collapse: collapse; margin-bottom: 10pt; }
        table.zx-fields td { padding: 3pt 4pt; vertical-align: top; width: 25%; }
        table.zx-fields td.zx-label { color: #5E5457; }
        h2.zx-section { font-size: 11pt; margin: 10pt 0 4pt; color: #7A0E1E; }
        table.zx-rows { width: 100%; border-collapse: collapse; margin-bottom: 10pt; }
        table.zx-rows th { background: #FAF8F7; border-bottom: 1px solid #CDBFC2; text-align: {{ $start }}; padding: 4pt; font-size: 9pt; }
        table.zx-rows td { border-bottom: 1px solid #EEE7E8; padding: 4pt; }
        td.zx-item-image { width: 46pt; }
        td.zx-item-image img { width: 42pt; height: 42pt; display: block; }
        .zx-in-words { margin: 8pt 0; font-weight: bold; }
        .zx-draft { color: #5E5457; font-weight: bold; border: 2px solid #CDBFC2; padding: 2pt 6pt; display: inline-block; margin-top: 4pt; }
        table.zx-parties { width: 100%; border-collapse: collapse; margin-bottom: 12pt; }
        table.zx-parties td { vertical-align: top; }
        td.zx-party { width: 55%; }
        .zx-party-name { font-size: 12pt; font-weight: bold; margin: 2pt 0; }
        td.zx-doc-info { text-align: {{ $end }}; }
        td.zx-doc-info table { border-collapse: collapse; margin-{{ $start }}: auto; }
        td.zx-doc-info td { padding: 1pt 0; padding-{{ $start }}: 12pt; }
        table.zx-lines th.zx-amount, table.zx-lines td.zx-amount, table.zx-totals td.zx-amount, table.zx-schedule td.zx-amount { text-align: {{ $end }}; white-space: nowrap; }
        table.zx-lines .zx-num { width: 18pt; color: #5E5457; }
        .zx-free { color: #1E7A3C; font-size: 9pt; font-weight: bold; }
        table.zx-bottom { width: 100%; border-collapse: collapse; margin-top: 4pt; }
        table.zx-bottom > tbody > tr > td, table.zx-bottom > tr > td { vertical-align: top; }
        td.zx-notes { width: 55%; padding-{{ $end }}: 16pt; }
        td.zx-totals-cell { width: 45%; }
        table.zx-totals { width: 100%; border-collapse: collapse; }
        table.zx-totals td { padding: 3pt 4pt; }
        table.zx-totals tr.zx-grand td { font-weight: bold; font-size: 12pt; border-top: 2px solid #1C1517; border-bottom: 1px solid #CDBFC2; }
        table.zx-totals tr.zx-paid td { color: #1E7A3C; font-weight: bold; text-align: {{ $end }}; }
        table.zx-totals tr.zx-second td { color: #5E5457; font-size: 9pt; text-align: {{ $end }}; padding-top: 0; }
        table.zx-totals tr.zx-due td { font-weight: bold; color: #7A0E1E; }
        table.zx-schedule { border-collapse: collapse; margin-bottom: 8pt; }
        table.zx-schedule td { padding: 1pt 0; padding-{{ $end }}: 12pt; }
        table.zx-signatures { width: 100%; margin-top: 36pt; border-collapse: collapse; }
        table.zx-signatures td.zx-gap { width: 20%; border-top: 0; }
        table.zx-signatures td { width: 40%; padding-top: 4pt; border-top: 1px solid #CDBFC2; color: #5E5457; font-size: 9pt; }
        .zx-printed { margin-top: 10pt; }
        .zx-print-actions { position: fixed; top: 12px; {{ $end }}: 12px; }
        @media print { .zx-print-actions { display: none; } }
        {!! $css !!}
    </style>
</head>
<body>
{!! $body !!}
</body>
</html>
