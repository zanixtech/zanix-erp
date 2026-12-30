<?php

namespace App\Selling;

use App\Dashboard\HomeFigures;
use App\Documents\DocumentUrls;
use App\Metadata\DocStatus;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Printing\Money;
use App\Selling\Controllers\CustomerAdjustmentController;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * "Connections", the first tab of a customer's page (Aga, 2026-12-30): what they
 * bought, owe, paid and returned in the user's company, and their latest invoices,
 * payments and adjustments. Only the documents the user may see are counted and
 * listed; the balance is the one on the Customer Statement.
 */
final class CustomerOverview
{
    private const LATEST = 5;

    private HomeFigures $figures;

    private User $user;

    private int $customer;

    /** @return array{cards: list<array<string, mixed>>, sections: list<array<string, mixed>>}|null */
    public function for(Document $customer, User $user): ?array
    {
        $this->user = $user;
        $this->customer = (int) $customer->getKey();
        $this->figures = new HomeFigures($user);
        if (! $this->figures->company()) {
            return null;
        }

        $cards = $this->cards();
        $sections = array_values(array_filter([$this->invoices(), $this->payments(), $this->adjustments()]));

        return $cards || $sections ? ['cards' => $cards, 'sections' => $sections] : null;
    }

    /** @return list<array{label: string, value: string, sub: string, tone: string}> */
    private function cards(): array
    {
        $cards = [];
        if ($this->figures->can('sales_invoice')) {
            $sold = $this->rows('sales_invoice')->where('docstatus', 1)->selectRaw('count(*) as n, coalesce(sum(base_grand_total), 0) as total')->first();
            $cards[] = ['label' => __('Total Sold'), 'value' => $this->figures->money((string) $sold->total), 'sub' => trans_choice(':count invoice|:count invoices', (int) $sold->n), 'tone' => 'indigo'];
        }
        // The balance is for those who may see invoices or payments, not everyone who may open a customer.
        $balance = $this->figures->can('sales_invoice') || $this->figures->can('payment_entry')
            ? CustomerAdjustmentController::balance($this->figures->company()->id, $this->customer) : null;
        $owes = $balance !== null && bccomp($balance, '0', 3) > 0;
        $balance !== null && $cards[] = ['label' => __('Outstanding Receivable'), 'value' => $this->figures->money($owes ? $balance : '0'), 'sub' => $owes ? __('They owe you') : __('Nothing owed'), 'tone' => $owes ? 'amber' : 'green'];
        if ($this->figures->can('payment_entry')) {
            $paid = $this->rows('payment_entry')->where(['docstatus' => 1, 'payment_type' => 'Receive'])->selectRaw('count(*) as n, coalesce(sum(total_paid), 0) as total')->first();
            $cards[] = ['label' => __('Total Received'), 'value' => $this->figures->money((string) $paid->total), 'sub' => trans_choice(':count payment|:count payments', (int) $paid->n), 'tone' => 'green'];
        }
        $credit = $balance !== null && bccomp($balance, '0', 3) < 0;
        $balance !== null && $cards[] = ['label' => __('We Owe Customer'), 'value' => $this->figures->money($credit ? ltrim($balance, '-') : '0'), 'sub' => $credit ? __('Their credit') : __('No credit'), 'tone' => 'blue'];
        if ($this->figures->can('sales_return')) {
            $back = $this->rows('sales_return')->where('docstatus', 1)->selectRaw('count(*) as n, coalesce(sum(round(grand_total * conversion_rate, 3)), 0) as total')->first();
            $cards[] = ['label' => __('Sales Returns'), 'value' => (string) $back->n, 'sub' => (int) $back->n ? $this->figures->money((string) $back->total) : __('None'), 'tone' => 'red'];
        }

        return $cards;
    }

    private function invoices(): ?array
    {
        if (! $this->figures->can('sales_invoice')) {
            return null;
        }
        $currencies = $this->currencies();

        return $this->section('sales_invoice', __('Recent Sales Invoices'), __('No sales invoices yet.'),
            [__('ID'), __('Date'), [__('Total')], [__('Outstanding')], __('Status')],
            $this->latest('sales_invoice')->map(function (object $i) use ($currencies) {
                $money = fn ($v) => $this->inCurrency((string) $v, $currencies[$i->currency_id] ?? null);
                $open = (int) $i->docstatus === 1 && bccomp((string) $i->outstanding_amount, '0', 3) > 0;

                // A draft or cancelled invoice owes nothing, whatever its amount.
                return [$i, [['text' => $money($i->grand_total)], ['text' => (int) $i->docstatus === 1 ? $money($i->outstanding_amount) : '—', 'tone' => $open ? 'amber' : 'muted'],
                    $this->status($i, (int) $i->docstatus === 1 ? (string) $i->status : null)]];
            }));
    }

    private function payments(): ?array
    {
        if (! $this->figures->can('payment_entry')) {
            return null;
        }
        $latest = $this->latest('payment_entry', fn (Builder $q) => $q->where('payment_type', 'Receive'));
        $methods = DB::table('payment_entry_lines as l')->join('payment_methods as m', 'm.id', '=', 'l.payment_method_id')->where('l.parent_type', 'payment_entry')
            ->whereIn('l.parent_id', $latest->pluck('id'))->orderBy('l.idx')->get(['l.parent_id', 'm.method_name'])->groupBy('parent_id');

        return $this->section('payment_entry', __('Recent Payments Received'), __('No payments yet.'),
            [__('ID'), __('Date'), __('Payment Method'), [__('Amount')], __('Status')],
            $latest->map(fn (object $p) => [$p, [['text' => ($methods[$p->id] ?? collect())->pluck('method_name')->unique()->join(', ') ?: '—'], ['text' => $this->figures->money((string) $p->total_paid)], $this->status($p)]]));
    }

    private function adjustments(): ?array
    {
        if (! $this->figures->can('customer_adjustment') || ($latest = $this->latest('customer_adjustment'))->isEmpty()) {
            return null;
        }

        return $this->section('customer_adjustment', __('Recent Adjustments'), '',
            [__('ID'), __('Date'), __('Reason'), [__('Amount')], __('Status')],
            $latest->map(fn (object $a) => [$a, [['text' => __($a->reason)],
                ['text' => ($a->direction === CustomerAdjustmentController::LESS ? '−' : '+').$this->figures->money((string) $a->amount)], $this->status($a)]]));
    }

    /**
     * A table of documents: number and date first, then the cells given. A column in an array is an amount.
     *
     * @param  list<string|array{0: string}>  $columns
     */
    private function section(string $docType, string $title, string $empty, array $columns, iterable $rows): array
    {
        return [
            'title' => $title, 'empty' => $empty, 'url' => DocumentUrls::list($docType).'?'.http_build_query(['customer_id' => $this->customer]),
            'columns' => array_map(fn ($c) => ['label' => is_array($c) ? $c[0] : $c, 'amount' => is_array($c)], $columns),
            'rows' => collect($rows)->map(fn (array $r) => ['id' => (int) $r[0]->id, 'name' => $r[0]->name, 'url' => DocumentUrls::edit($docType, $r[0]->id),
                'cells' => [['text' => Carbon::parse($r[0]->posting_date)->translatedFormat('M j, Y')], ...$r[1]]])->values()->all(),
        ];
    }

    /** @return array{text: string, badge: string} */
    private function status(object $row, ?string $settled = null): array
    {
        $state = DocStatus::from((int) $row->docstatus);

        return $state === DocStatus::Submitted && filled($settled)
            ? ['text' => __($settled), 'badge' => match ($settled) {
                'Paid' => 'success', 'Partly Paid' => 'warning', 'Unpaid' => 'danger', default => 'gray'
            }]
            : ['text' => $state->label(), 'badge' => $state === DocStatus::Submitted ? 'success' : 'gray'];
    }

    private function latest(string $docType, ?callable $only = null)
    {
        return $this->rows($docType)->when($only, $only)->orderByDesc('posting_date')->orderByDesc('id')->limit(self::LATEST)->get();
    }

    /** This customer's documents in the company, only those the user may see. */
    private function rows(string $name): Builder
    {
        $docType = DocType::named($name);

        return app(Permissions::class)->scope(Document::for($docType)->newQuery(), $docType, $this->user)->toBase()
            ->where(['company_id' => $this->figures->company()->id, 'customer_id' => $this->customer]);
    }

    private function currencies(): array
    {
        return DB::table('currencies')->get(['id', 'code', 'fraction_digits'])->keyBy('id')->all();
    }

    private function inCurrency(string $amount, ?object $currency): string
    {
        return trim(($currency->code ?? '').' '.Money::format($amount, (int) ($currency->fraction_digits ?? 0)));
    }
}
