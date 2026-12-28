<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <title>{{ $invoice->name }}</title>
    <style>
        @page { size: 80mm auto; margin: 0; }
        body { width: 72mm; margin: 0 auto; padding: 4mm 0; font-family: system-ui, -apple-system, 'Segoe UI', Tahoma, sans-serif; font-size: 12px; color: #000; }
        h1 { font-size: 15px; text-align: center; margin: 0 0 2px; }
        .center { text-align: center; }
        .muted { color: #333; font-size: 11px; }
        table { width: 100%; border-collapse: collapse; margin-top: 6px; }
        td { padding: 2px 0; vertical-align: top; }
        td.num { text-align: end; white-space: nowrap; }
        .line td { border-top: 1px dashed #000; }
        .total td { font-weight: 700; font-size: 14px; }
        .barcode { margin-top: 8px; text-align: center; }
        .barcode svg { max-width: 100%; height: 40px; }
        @media screen { body { box-shadow: 0 0 0 1px #ddd; padding: 4mm; } }
    </style>
</head>
<body onload="window.print()">
    <h1>{{ $company->name }}</h1>
    @if ($company->tax_id)<div class="center muted">{{ __('Tax ID') }}: {{ $company->tax_id }}</div>@endif
    <div class="center muted">{{ $invoice->name }} · {{ $invoice->posting_date->format('Y-m-d') }} {{ $invoice->created_at?->format('H:i') }}</div>
    @if ($cashier)<div class="center muted">{{ __('Cashier') }}: {{ $cashier }}</div>@endif

    <table>
        @foreach ($lines as $line)
            <tr><td colspan="2">{{ $line->item_name }}@if ($line->is_free_item) ({{ __('free') }})@endif</td></tr>
            <tr><td class="muted">{{ rtrim(rtrim((string) $line->qty, '0'), '.') }}{{ isset($units[$line->id]) ? ' '.$units[$line->id] : '' }} × {{ $money($line->rate) }}@if ((float) $line->discount_percentage > 0) (−{{ rtrim(rtrim((string) $line->discount_percentage, '0'), '.') }}%)@endif</td><td class="num">{{ $money($line->amount) }}</td></tr>
        @endforeach
        <tr class="line"><td>{{ __('Total') }}</td><td class="num">{{ $money($invoice->total) }}</td></tr>
        @if ((float) $invoice->referral_discount > 0)<tr><td>{{ __('Referral Discount') }}</td><td class="num">−{{ $money($invoice->referral_discount) }}</td></tr>@endif
        @foreach ($taxes as $tax)
            <tr><td>{{ $tax->description ?: __('Tax') }} {{ rtrim(rtrim((string) $tax->rate, '0'), '.') }}%</td><td class="num">{{ $money($tax->tax_amount) }}</td></tr>
        @endforeach
        <tr class="total"><td>{{ __('To Pay') }}</td><td class="num">{{ $money($invoice->grand_total) }} {{ $currency }}</td></tr>
        @if ((float) $invoice->loyalty_amount > 0)<tr><td>{{ __('Points Value') }}</td><td class="num">−{{ $money($invoice->loyalty_amount) }}</td></tr>@endif
        @foreach ($payments as $payment)
            <tr><td>{{ $payment->method_name }}</td><td class="num">{{ $money($payment->amount) }}</td></tr>
        @endforeach
        @if ((float) $change > 0)<tr><td>{{ __('Change') }}</td><td class="num">{{ $money($change) }}</td></tr>@endif
        @if ((float) $invoice->outstanding_amount > 0)<tr><td>{{ __('Still Owed') }}</td><td class="num">{{ $money($invoice->outstanding_amount) }}</td></tr>@endif
        @if ((int) $invoice->loyalty_points > 0)<tr><td colspan="2" class="muted">{{ __('Points earned: :points', ['points' => $invoice->loyalty_points]) }}</td></tr>@endif
    </table>

    <div class="barcode">{!! $barcode !!}</div>
    <div class="center muted">{{ __('Keep this receipt for returns.') }}</div>
    <div class="center">{{ __('Thank you!') }}</div>
</body>
</html>
