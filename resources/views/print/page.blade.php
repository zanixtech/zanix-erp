<!DOCTYPE html>
<html lang="{{ $context['print']['language'] }}" dir="{{ $context['print']['direction'] }}">
<head>
    <meta charset="utf-8">
    <title>{{ $context['print']['doctype'] }} {{ $context['doc']['title'] }}</title>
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
        .zx-print-doc { text-align: end; }
        .zx-print-doc h1 { font-size: 15pt; margin: 0; }
        .zx-muted { color: #5E5457; font-size: 9pt; }
        .zx-cancelled { color: #C8102E; font-weight: bold; border: 2px solid #C8102E; padding: 2pt 6pt; display: inline-block; margin-top: 4pt; }
        table.zx-fields { width: 100%; border-collapse: collapse; margin-bottom: 10pt; }
        table.zx-fields td { padding: 3pt 4pt; vertical-align: top; width: 25%; }
        table.zx-fields td.zx-label { color: #5E5457; }
        h2.zx-section { font-size: 11pt; margin: 10pt 0 4pt; color: #7A0E1E; }
        table.zx-rows { width: 100%; border-collapse: collapse; margin-bottom: 10pt; }
        table.zx-rows th { background: #FAF8F7; border-bottom: 1px solid #CDBFC2; text-align: start; padding: 4pt; font-size: 9pt; }
        table.zx-rows td { border-bottom: 1px solid #EEE7E8; padding: 4pt; }
        td.zx-item-image { width: 46pt; }
        td.zx-item-image img { max-width: 42pt; max-height: 42pt; display: block; }
        .zx-in-words { margin: 8pt 0; font-weight: bold; }
        .zx-print-actions { position: fixed; top: 12px; inset-inline-end: 12px; }
        @media print { .zx-print-actions { display: none; } }
        {!! $css !!}
    </style>
</head>
<body>
{!! $body !!}
</body>
</html>
