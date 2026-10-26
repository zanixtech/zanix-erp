{{-- Company and document title, shared by the standard and trade formats. --}}
<table class="zx-print-header"><tr>
    <td>
        @if ($company['logo'])
            <img src="{{ $company['logo'] }}" alt="" class="zx-print-logo">
        @endif
        <div class="zx-print-company">{{ $company['name'] }}</div>
        @if ($company['address'] ?? null)
            <div class="zx-muted">{!! nl2br(e($company['address'])) !!}</div>
        @endif
        @if (($company['phone'] ?? null) || ($company['email'] ?? null))
            <div class="zx-muted" dir="ltr">{{ implode(' · ', array_filter([$company['phone'] ?? null, $company['email'] ?? null])) }}</div>
        @endif
        @if ($company['tax_id'])
            <div class="zx-muted">{{ __('Tax ID') }}: {{ $company['tax_id'] }}</div>
        @endif
    </td>
    <td class="zx-print-doc">
        <h1>{{ $print['doctype'] }}</h1>
        <div>{{ $doc['name'] ?? $doc['title'] }}</div>
        @if ($doc['is_cancelled'] ?? false)
            <div class="zx-cancelled">{{ __('Cancelled') }}</div>
        @elseif ($doc['is_draft'] ?? false)
            <div class="zx-draft">{{ __('Draft') }}</div>
        @endif
    </td>
</tr></table>
