<?php

namespace App\Documents;

use App\Audit\Activity;
use App\ErpNext\Links;
use App\Metadata\DocStatus;
use App\Models\Currency;
use App\Models\DocType;
use App\Models\Document;
use App\Models\DocumentActivity;
use App\Printing\Money;
use App\Printing\PrintContext;
use App\Selling\DeliveryNoteScreen;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The panel beside a sales or purchase document: its status, its amounts with
 * every discount, the details at a glance, and when it was made, submitted
 * and changed, and by whom. Read only; built from the saved document.
 */
class DocumentSummary
{
    public static function applies(Document $document): bool
    {
        return PrintContext::isTrade($document->docType());
    }

    /**
     * @return array{status: list<array{label: string, color: string}>, amounts: list<array{label: string, value: string, strong?: bool, color?: string}>,
     *               details: list<array{label: string, value: string, sub?: string, url?: ?string}>, timeline: list<array{label: string, when: string, who: ?string}>}
     */
    public function for(Document $document): array
    {
        $currency = Currency::query()->find($document->getAttribute('currency_id'));
        $digits = (int) ($currency?->fraction_digits ?? 0);
        $money = fn ($value) => trim(($currency?->code ?? '').' '.Money::exact((string) ($value ?? '0'), $digits));

        return [
            'status' => $this->status($document),
            'amounts' => $this->amounts($document, $money),
            'details' => $this->details($document, $currency, $money),
            'timeline' => $this->timeline($document),
        ];
    }

    /** @return list<array{label: string, color: string}> */
    private function status(Document $document): array
    {
        $state = $document->docstatus instanceof DocStatus ? $document->docstatus : DocStatus::Draft;
        $badges = [['label' => $state->label(), 'color' => match ($state) {
            DocStatus::Submitted => 'success', DocStatus::Cancelled => 'danger', default => 'gray'
        }]];

        $status = (string) $document->getAttribute('status');
        if ($state === DocStatus::Submitted && $status !== '' && $status !== 'Submitted') {
            $badges[] = ['label' => $document->docType()->name === 'delivery_note' ? DeliveryNoteScreen::stateLabel(DeliveryNoteScreen::state($document)) : __($status), 'color' => match ($status) {
                'Paid' => 'success', 'Partly Paid' => 'warning', 'Unpaid' => 'danger', default => 'gray'
            }];
        }
        $due = $document->getAttribute('due_date');
        if ($state === DocStatus::Submitted && $due && bccomp((string) $document->getAttribute('outstanding_amount'), '0', 3) > 0 && Carbon::parse($due)->isBefore(today())) {
            $badges[] = ['label' => trans_choice('Overdue by :count day|Overdue by :count days', (int) Carbon::parse($due)->diffInDays(today())), 'color' => 'danger'];
        }
        if (Links::imported($document->docType()->name, (int) $document->getKey())) {
            $badges[] = ['label' => __('Imported from ERPNext'), 'color' => 'info'];
        }

        return $badges;
    }

    /** @return list<array{label: string, value: string, strong?: bool, color?: string}> */
    private function amounts(Document $document, callable $money): array
    {
        $get = fn (string $field) => $document->docType()->field($field) ? $document->getAttribute($field) : null;
        $has = fn (?string $value) => $value !== null && bccomp((string) $value, '0', 3) !== 0;

        // What the lines would cost at the price list, and what their own discounts took off.
        $rows = $document->docType()->tableFields()->contains('fieldname', 'items')
            ? DB::table($document->docType()->childDocType($document->docType()->tableFields()->firstWhere('fieldname', 'items'))->table_name)
                ->where(['parent_type' => $document->docType()->name, 'parent_id' => $document->getKey(), 'parent_field' => 'items'])
                ->get(['qty', 'price_list_rate', 'amount', ...($document->docType()->name === 'sales_return' ? ['is_kept'] : [])])
            : collect();
        // Free goods a customer keeps and pays for come off a return, on rows of their own.
        [$kept, $rows] = $rows->partition(fn ($r) => ! empty($r->is_kept));
        $paidFor = $kept->reduce(fn (string $sum, $r) => bcsub($sum, (string) $r->amount, 3), '0');
        // A line sold above its list price counts as no discount, so it can't hide another line's discount.
        $discount = $rows->reduce(function (string $sum, $r) {
            $off = $r->price_list_rate !== null ? bcsub(bcmul((string) $r->qty, (string) $r->price_list_rate, 3), (string) $r->amount, 3) : '0';

            return bccomp($off, '0', 3) > 0 ? bcadd($sum, $off, 3) : $sum;
        }, '0');
        // A return keeps no total before taxes of its own: it is what its rows add up to.
        $total = (string) ($get('total') ?? bcsub($rows->reduce(fn (string $sum, $r) => bcadd($sum, (string) $r->amount, 3), '0'), $paidFor, 3));

        $lines = [];
        $before = bcadd($total, $paidFor, 3);
        if (bccomp($discount, '0', 3) > 0) {
            $lines[] = ['label' => __('At price list'), 'value' => $money(bcadd($before, $discount, 3))];
            $lines[] = ['label' => __('Line discounts'), 'value' => '−'.$money($discount), 'color' => 'success'];
        }
        if ($has($paidFor)) {
            $lines[] = ['label' => __('Goods that came back'), 'value' => $money($before)];
            $lines[] = ['label' => __('Free ones they keep'), 'value' => '−'.$money($paidFor)];
        }
        $lines[] = ['label' => __('Total'), 'value' => $money($total)];
        $has($get('referral_discount')) && $lines[] = ['label' => __('Referral discount'), 'value' => '−'.$money($get('referral_discount')), 'color' => 'success'];
        $has($get('total_taxes')) && $lines[] = ['label' => __('Taxes'), 'value' => $money($get('total_taxes'))];
        $lines[] = ['label' => __('Grand Total'), 'value' => $money($get('grand_total')), 'strong' => true];

        // What settled the Grand Total besides money: tax withheld, points, returns and return credits.
        // Each has its own line, so "Paid" is only what was paid.
        $kind = $document->docType()->name;
        $invoice = in_array($kind, ['sales_invoice', 'purchase_invoice'], true);
        $returned = $invoice ? (string) DB::table(str_replace('invoice', 'return', $kind).'s')
            ->where(['return_against_id' => $document->getKey(), 'docstatus' => 1])->sum('applied_to_invoice') : '0';
        $used = fn (string $source) => $invoice ? (string) DB::table('credit_allocations')
            ->where(['parent_type' => $kind, 'parent_id' => $document->getKey(), 'source_type' => $source])->sum('amount') : '0';
        $settled = [
            [__('Tax withheld'), (string) ($get('withholding_amount') ?? '0')],
            [__('Points used'), (string) ($get('loyalty_amount') ?? '0')],
            [__('Returned'), $returned],
            [__('Return credit used'), $used(str_replace('invoice', 'return', $kind))],
            [__('Balance adjustment'), $used('customer_adjustment')],
        ];
        foreach ($settled as [$label, $amount]) {
            $has($amount) && $lines[] = ['label' => $label, 'value' => '−'.$money($amount)];
        }

        if ($get('outstanding_amount') !== null && $document->docstatus === DocStatus::Submitted) {
            $outstanding = (string) $get('outstanding_amount');
            $paid = array_reduce($settled, fn (string $left, array $s) => bcsub($left, $s[1], 3), bcsub((string) $get('grand_total'), $outstanding, 3));
            $lines[] = ['label' => __('Paid'), 'value' => $money($paid), 'color' => 'success'];
            $lines[] = ['label' => __('Outstanding'), 'value' => $money($outstanding), 'strong' => true, 'color' => bccomp($outstanding, '0', 3) > 0 ? 'danger' : 'success'];
        }
        if ($has($get('applied_to_invoice'))) {
            $lines[] = ['label' => __('Taken off the invoice'), 'value' => $money($get('applied_to_invoice'))];
        }
        if ($has($get('refunded_amount'))) {
            $lines[] = ['label' => __('Given back'), 'value' => $money($get('refunded_amount'))];
        }

        return $lines;
    }

    /** @return list<array{label: string, value: string, sub?: string, url?: ?string}> */
    private function details(Document $document, ?Currency $currency, callable $money): array
    {
        $docType = $document->docType();
        $title = function (string $field) use ($docType, $document): ?string {
            $link = $docType->field($field);
            $id = $document->getAttribute($field);
            if (! $link || ! $id) {
                return null;
            }
            $target = DocType::byName($link->linkTarget());

            return $target ? Document::for($target)->newQuery()->find($id)?->title() : null;
        };
        $date = fn ($value) => $value ? Carbon::parse($value)->toDateString() : null;

        $details = array_filter([
            ['label' => __('Customer'), 'value' => $title('customer_id') ?? $document->getAttribute('new_customer_name')],
            ['label' => __('Supplier'), 'value' => $title('supplier_id')],
            ['label' => __('Date'), 'value' => $date($document->getAttribute('posting_date'))],
            ['label' => __('Due Date'), 'value' => $date($document->getAttribute('due_date'))],
            ['label' => __('Good until'), 'value' => $date($document->getAttribute('valid_till'))],
            ['label' => __('Lines'), 'value' => trans_choice(':count line, :qty in all|:count lines, :qty in all', $this->lineCount($document), ['qty' => self::plain($this->quantity($document))])],
            ['label' => __('Warehouse'), 'value' => $title('set_warehouse_id')],
            ['label' => __('Delivery Van'), 'value' => $title('delivery_van_id')],
            ['label' => __('Price List'), 'value' => $title('price_list_id')],
            ['label' => __('Sales Person'), 'value' => $title('sales_person_id')],
            ($base = Currency::query()->find(DB::table('companies')->where('id', $document->getAttribute('company_id'))->value('default_currency_id')))
                && $currency && $currency->id !== $base->id && $docType->field('base_grand_total')
                ? ['label' => __('In company currency'), 'value' => $base->code.' '.Money::exact((string) $document->getAttribute('base_grand_total'), (int) $base->fraction_digits)
                    .' ('.__('rate :rate', ['rate' => self::plain((string) $document->getAttribute('conversion_rate'))]).')'] : null,
        ], fn ($d) => $d !== null && filled($d['value']));

        // What came after it: returns against it, payments allocated to it and discounts given on it.
        $kind = $docType->name;
        if (in_array($kind, ['sales_invoice', 'purchase_invoice'], true)) {
            foreach (DB::table(str_replace('invoice', 'return', $kind).'s')->where(['return_against_id' => $document->getKey(), 'docstatus' => 1])->get(['id', 'name', 'grand_total']) as $r) {
                $details[] = ['label' => __('Return'), 'value' => $r->name, 'sub' => $money($r->grand_total), 'url' => DocumentUrls::edit(str_replace('invoice', 'return', $kind), $r->id)];
            }
            $payments = DB::table('payment_entry_references as r')->join('payment_entries as p', 'p.id', '=', 'r.parent_id')
                ->where(['r.parent_type' => 'payment_entry', 'r.reference_type' => $kind, 'r.reference_id' => $document->getKey(), 'p.docstatus' => 1])
                ->orderBy('p.posting_date')->get(['p.id', 'p.name', 'p.posting_date', 'r.allocated_amount']);
            foreach ($payments as $p) {
                $details[] = ['label' => __('Payment'), 'value' => $p->name, 'sub' => $money($p->allocated_amount).' · '.Carbon::parse($p->posting_date)->toDateString(), 'url' => DocumentUrls::edit('payment_entry', $p->id)];
            }
            if ($kind === 'sales_invoice') {
                foreach (DB::table('invoice_discounts')->where(['sales_invoice_id' => $document->getKey(), 'docstatus' => 1])->orderBy('posting_date')->get(['id', 'name', 'posting_date', 'amount']) as $d) {
                    $details[] = ['label' => __('Discount'), 'value' => $d->name, 'sub' => $money($d->amount).' · '.Carbon::parse($d->posting_date)->toDateString(), 'url' => DocumentUrls::edit('invoice_discount', $d->id)];
                }
            }
        }

        return array_values($details);
    }

    /** @return list<array{label: string, when: string, who: ?string}> */
    private function timeline(Document $document): array
    {
        $activities = DocumentActivity::query()->with('user')->where(['doc_type_id' => $document->docType()->id, 'document_id' => $document->getKey()])
            ->whereIn('action', [Activity::Created->value, Activity::Submitted->value, Activity::Cancelled->value, Activity::Amended->value])->orderBy('id')->get();
        $when = fn ($at) => Carbon::parse($at)->timezone(config('app.timezone'))->format('Y-m-d H:i');
        $imported = Links::imported($document->docType()->name, (int) $document->getKey());

        $timeline = [];
        if ($imported) {
            $timeline[] = ['label' => __('Made in ERPNext'), 'when' => $when($document->getAttribute('created_at')), 'who' => null];
        }
        foreach ($activities as $a) {
            $timeline[] = ['label' => match (Activity::from($a->action)) {
                Activity::Created => __('Created'), Activity::Submitted => __('Submitted'), Activity::Cancelled => __('Cancelled'), default => __('Amended'),
            }, 'when' => $when($a->created_at), 'who' => $a->user?->name];
        }
        if (! $imported && ! $activities->contains('action', Activity::Created->value)) {
            array_unshift($timeline, ['label' => __('Created'), 'when' => $when($document->getAttribute('created_at')), 'who' => null]);
        }
        $timeline[] = ['label' => __('Last changed'), 'when' => $when($document->getAttribute('updated_at')), 'who' => null];

        return $timeline;
    }

    /** A stored number without trailing zeros: "30.000000" → "30", "2.500" → "2.5", "30" stays "30". */
    private static function plain(string $number): string
    {
        return str_contains($number, '.') ? (rtrim(rtrim($number, '0'), '.') ?: '0') : ($number === '' ? '0' : $number);
    }

    /** All its lines' quantities; a return adds up what came back, without the free goods they keep. */
    private function quantity(Document $document): string
    {
        $table = $document->docType()->name;
        if (! in_array($table, ['sales_return', 'purchase_return'], true)) {
            return (string) $document->getAttribute('total_qty');
        }

        return (string) DB::table($table.'_items')->where(['parent_type' => $table, 'parent_id' => $document->getKey()])
            ->when($table === 'sales_return', fn ($q) => $q->where('is_kept', false))->sum('qty');
    }

    private function lineCount(Document $document): int
    {
        $items = $document->docType()->tableFields()->firstWhere('fieldname', 'items');

        return $items ? DB::table($document->docType()->childDocType($items)->table_name)
            ->where(['parent_type' => $document->docType()->name, 'parent_id' => $document->getKey(), 'parent_field' => 'items'])->count() : 0;
    }
}
