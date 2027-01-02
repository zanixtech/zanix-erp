{{--
    Quotations, orders, deliveries, receipts and invoices (spec §4.6): what the customer or
    supplier needs to read, nothing internal (accounts, cost centers, conversion factors).
    Trusted code; customers' own formats use sandboxed Twig and still get every field.
--}}
@php
    $nonZero = fn (string $field) => isset($raw[$field]) && is_numeric($raw[$field]) && bccomp((string) $raw[$field], '0', 3) !== 0;
    $rows = $doc['items'] ?? [];
    $withImages = collect($rows)->contains(fn ($r) => ! empty($r['image']));
    $withDiscount = collect($rows)->contains(fn ($r) => ($r['discount_percentage'] ?? '') !== '' && (float) str_replace(',', '', $r['discount_percentage']) != 0);
    $withAmountOff = collect($rows)->contains(fn ($r) => ($r['discount_amount'] ?? '') !== '');
    $dates = array_values(array_filter(['posting_date', 'valid_till', 'delivery_date', 'schedule_date', 'due_date', 'bill_no', 'bill_date'], fn ($f) => ($doc[$f] ?? '') !== ''));
    $foreign = $currency['code'] && $currency['code'] !== $company['currency'];
    $taxes = array_values(array_filter($doc['taxes'] ?? [], fn ($t) => ($t['tax_amount'] ?? '') !== ''));
    $schedule = $doc['payment_schedule'] ?? [];
@endphp

@include('print._header')

<table class="zx-parties"><tr>
    <td class="zx-party">
        @if ($party)
            <div class="zx-muted">{{ $party['label'] }}</div>
            <div class="zx-party-name">{{ $party['name'] }}</div>
            @if ($party['address'])<div>{!! nl2br(e($party['address'])) !!}</div>@endif
            @if ($party['phone'])<div dir="ltr" class="zx-inline-ltr">{{ $party['phone'] }}</div>@endif
            @if ($party['tax_id'])<div class="zx-muted">{{ __('Tax ID') }}: {{ $party['tax_id'] }}</div>@endif
        @endif
    </td>
    <td class="zx-doc-info">
        <table>
            @foreach ($dates as $field)
                <tr><td class="zx-muted">{{ $labels[$field] ?? $field }}</td><td>{{ $doc[$field] }}</td></tr>
            @endforeach
            {{-- A delivery: its order, who takes it there, and who received it. --}}
            @if (array_key_exists('delivery_van_id', $raw) && array_key_exists('received_by', $raw))
                @if (($doc['sales_order_id'] ?? '') !== '')
                    <tr><td class="zx-muted">{{ __('Order') }}</td><td>{{ $doc['sales_order_id'] }}</td></tr>
                @endif
                <tr><td class="zx-muted">{{ __('Who delivers') }}</td><td>{{ ($doc['delivery_van_id'] ?? '') !== '' ? $doc['delivery_van_id'] : __('Customer collects') }}</td></tr>
                @if (($doc['received_by'] ?? '') !== '' && ! ($doc['is_draft'] ?? false))
                    <tr><td class="zx-muted">{{ __('Received by') }}</td><td>{{ $doc['received_by'] }}, {{ $doc['received_on'] }}</td></tr>
                @endif
            @endif
            @if ($foreign)
                <tr><td class="zx-muted">{{ $labels['currency_id'] ?? __('Currency') }}</td><td>{{ $currency['code'] }}</td></tr>
                @if (($doc['conversion_rate'] ?? '') !== '')
                    <tr><td class="zx-muted">{{ $labels['conversion_rate'] ?? __('Exchange Rate') }}</td><td>{{ $doc['conversion_rate'] }}</td></tr>
                @endif
            @endif
        </table>
    </td>
</tr></table>

<table class="zx-rows zx-lines">
    <thead><tr>
        <th class="zx-num">#</th>
        @if ($withImages)<th></th>@endif
        <th>{{ $labels['items.item_id'] ?? __('Item') }}</th>
        <th class="zx-amount">{{ $labels['items.qty'] ?? __('Quantity') }}</th>
        @if ($withDiscount || $withAmountOff)
            <th class="zx-amount">{{ $labels['items.price_list_rate'] ?? __('Price List Rate') }}</th>
            <th class="zx-amount">{{ $withAmountOff ? ($withDiscount ? __('Discount') : ($labels['items.discount_amount'] ?? __('Discount Amount'))) : ($labels['items.discount_percentage'] ?? __('Discount (%)')) }}</th>
        @endif
        <th class="zx-amount">{{ $labels['items.rate'] ?? __('Rate') }}</th>
        <th class="zx-amount">{{ $labels['items.amount'] ?? __('Amount') }}</th>
    </tr></thead>
    <tbody>
        @foreach ($rows as $row)
            <tr>
                <td class="zx-num">{{ $row['idx'] }}</td>
                @if ($withImages)<td class="zx-item-image">@if (! empty($row['image']))<img src="{{ $row['image'] }}" alt="" width="56" height="56" style="width: 15mm; height: 15mm;">@endif</td>@endif
                <td>
                    <div>{{ ($row['item_id'] ?? '') !== '' ? $row['item_id'] : ($row['item_name'] ?? '') }}</div>
                    @php($details = array_filter([
                        $row['item_code'] ?? null,
                        ($row['batch_id'] ?? '') !== '' ? __('Batch').': '.$row['batch_id'] : null,
                        ($row['serial_nos'] ?? '') !== '' ? __('Serial Numbers').': '.str_replace("\n", ', ', trim($row['serial_nos'])) : null,
                    ]))
                    @if ($details)<div class="zx-muted">{{ implode(' · ', $details) }}</div>@endif
                    @if (($row['is_free_item'] ?? '') === __('Yes'))<div class="zx-free">{{ __('Free') }}</div>@endif
                    @if (! ($doc['is_draft'] ?? false) && (float) str_replace(',', '', $row['came_back_qty'] ?? '0') > 0)
                        <div>{{ __('Came back') }}: {{ $row['came_back_qty'] }} {{ $row['uom_id'] ?? '' }}{{ ($row['came_back_serials'] ?? '') !== '' ? ' ('.str_replace("\n", ', ', trim($row['came_back_serials'])).')' : '' }}</div>
                    @endif
                </td>
                <td class="zx-amount">{{ $row['qty'] ?? '' }} {{ $row['uom_id'] ?? '' }}</td>
                @if ($withDiscount || $withAmountOff)
                    <td class="zx-amount">{{ $row['price_list_rate'] ?? '' }}</td>
                    <td class="zx-amount">{{ ($row['discount_percentage'] ?? '') !== '' ? $row['discount_percentage'].'%' : ($row['discount_amount'] ?? '') }}</td>
                @endif
                <td class="zx-amount">{{ $row['rate'] ?? '' }}</td>
                <td class="zx-amount">{{ $row['amount'] ?? '' }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<table class="zx-bottom"><tr>
    <td class="zx-notes">
        @if (! empty($doc['in_words']))
            <p class="zx-in-words"><span class="zx-muted">{{ __('In words') }}:</span> {{ $doc['in_words'] }}</p>
        @endif
        @if (count($schedule) > 1)
            <div class="zx-muted">{{ $labels['payment_schedule'] ?? __('Payment Schedule') }}</div>
            <table class="zx-schedule">
                @foreach ($schedule as $part)
                    <tr><td>{{ $part['due_date'] ?? '' }}</td><td class="zx-amount">{{ $part['payment_amount'] ?? '' }}</td></tr>
                @endforeach
            </table>
        @endif
        @if (($doc['remarks'] ?? '') !== '')
            <div class="zx-muted">{{ $labels['remarks'] ?? __('Remarks') }}</div>
            <div>{!! nl2br(e($doc['remarks'])) !!}</div>
        @endif
    </td>
    <td class="zx-totals-cell">
        <table class="zx-totals">
            <tr><td>{{ $labels['total'] ?? __('Total') }}</td><td class="zx-amount">{{ $doc['total'] ?? '' }}</td></tr>
            @if ($nonZero('referral_discount'))
                <tr><td>{{ $labels['referral_discount'] }}</td><td class="zx-amount">−{{ $doc['referral_discount'] }}</td></tr>
            @endif
            @if ($taxes)
                @if (($raw['net_total'] ?? null) !== ($raw['total'] ?? null))
                    <tr><td>{{ $labels['net_total'] ?? __('Net Total') }}</td><td class="zx-amount">{{ $doc['net_total'] }}</td></tr>
                @endif
                @foreach ($taxes as $tax)
                    <tr><td>{{ ($tax['description'] ?? '') !== '' ? $tax['description'] : ($tax['account_id'] ?? '') }}</td><td class="zx-amount">{{ $tax['tax_amount'] }}</td></tr>
                @endforeach
            @endif
            <tr class="zx-grand"><td>{{ $labels['grand_total'] ?? __('Grand Total') }}</td><td class="zx-amount">{{ $currency['code'] }} {{ $doc['grand_total'] ?? '' }}</td></tr>
            @if ($second)
                <tr class="zx-second"><td colspan="2">{{ isset($second['error']) ? $second['error'] : __('About :amount (:rate), for reference', ['amount' => $second['code'].' '.$second['amount'], 'rate' => $second['rate']]) }}</td></tr>
            @endif
            @isset($doc['taken_total'])
                <tr class="zx-due"><td>{{ __('Total without what came back') }}</td><td class="zx-amount">{{ $currency['code'] }} {{ $doc['taken_total'] }}</td></tr>
            @endisset
            @if ($nonZero('withholding_amount'))
                <tr><td>{{ $labels['withholding_amount'] }}</td><td class="zx-amount">−{{ $doc['withholding_amount'] }}</td></tr>
            @endif
            @if ($nonZero('loyalty_amount'))
                <tr><td>{{ $labels['loyalty_amount'] }}</td><td class="zx-amount">−{{ $doc['loyalty_amount'] }}</td></tr>
            @endif
            @if ($nonZero('deposit_amount'))
                <tr><td>{{ __('Deposit paid') }}</td><td class="zx-amount">−{{ $doc['deposit_amount'] }}</td></tr>
            @endif
            {{-- An order's deposit: the customer's receipt for it, and what the rest will be. --}}
            @if (isset($raw['deliver_in']) && $nonZero('paid_now_amount') && ! ($doc['is_draft'] ?? false) && ! ($doc['is_cancelled'] ?? false))
                <tr><td>{{ __('Deposit paid') }}</td><td class="zx-amount">−{{ $doc['paid_now_amount'] }}</td></tr>
                <tr class="zx-due"><td>{{ __('Left to pay') }}</td><td class="zx-amount">{{ $currency['code'] }} {{ \App\Printing\Money::exact(bcsub((string) $raw['grand_total'], (string) $raw['paid_now_amount'], 3), (int) ($currency['digits'] ?? 0)) }}</td></tr>
            @endif
            @if (isset($raw['outstanding_amount']) && ! ($doc['is_draft'] ?? false) && ! ($doc['is_cancelled'] ?? false))
                @if ($nonZero('outstanding_amount'))
                    @if ($raw['outstanding_amount'] !== $raw['grand_total'])
                        <tr class="zx-due"><td>{{ __('Balance due') }}</td><td class="zx-amount">{{ $currency['code'] }} {{ $doc['outstanding_amount'] }}</td></tr>
                    @endif
                @else
                    <tr class="zx-paid"><td colspan="2">{{ __('Paid in full') }}</td></tr>
                @endif
            @endif
        </table>
    </td>
</tr></table>

<table class="zx-signatures"><tr>
    <td>{{ __('Received by') }}</td>
    <td class="zx-gap"></td>
    <td>{{ __('Authorised signature') }}</td>
</tr></table>

<div class="zx-muted zx-printed">{{ __('Printed on :date by :user', ['date' => $print['date'], 'user' => $print['user'] ?? '']) }}</div>
