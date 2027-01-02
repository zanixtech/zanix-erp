<?php

namespace App\Selling;

use App\Documents\DocumentList;
use App\Metadata\DocStatus;
use App\Models\DocField;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Printing\Money;
use App\Reports\ReportResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The sales invoice list in its own design (Aga, 2027-01-02): tabs with how many invoices each holds, what is
 * left to collect, and the next step on every row. What may be seen, searched and filtered stays DocumentList's.
 */
final class SalesInvoiceList extends DesignedList
{
    public const TABS = ['all', 'collect', 'late', 'drafts', 'review', 'paid', 'cancelled'];

    /** The design's own columns; the invoice and its customer always show. */
    protected const OWN = ['due_date', 'grand_total', 'outstanding_amount', 'status'];

    /** Other columns anyone can turn on, beside those an administrator put in the list. */
    protected const MORE = ['territory_id', 'sales_person_id', 'delivery_van_id', 'set_warehouse_id'];

    private const OWES = 'sales_invoices.docstatus = 1 and sales_invoices.outstanding_amount > 0';

    /**
     * The oldest payment not made yet; a sale in parts is late as soon as one part is. Parts that don't add up to what
     * is owed (imported invoices) are not used, and without a due date it is owed from its date: as on Home (HomeFigures).
     */
    private const NEXT_DUE = "coalesce((select min(s.due_date) from payment_schedules s where s.parent_type = 'sales_invoice' and s.parent_id = sales_invoices.id and s.outstanding > 0 having sum(s.outstanding) = sales_invoices.outstanding_amount), sales_invoices.due_date, sales_invoices.posting_date)";

    private const REVIEW = 'sales_invoices.docstatus = 1 and sales_invoices.pos_review is not null and sales_invoices.pos_reviewed_at is null';

    private readonly string $today;

    public function __construct(DocType $docType, User $user)
    {
        parent::__construct($docType, $user);
        $this->today = now()->toDateString();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function page(string $tab, ?string $search, array $filters, ?string $sort, string $direction, int $page, int $perPage): array
    {
        $found = $this->found($search, $filters);
        $counts = $this->counts($found);
        $query = $this->only($found, $tab);
        $perPage = in_array($perPage, DocumentList::PAGE_SIZES, true) ? $perPage : DocumentList::PAGE_SIZES[0];
        $paginator = $this->sorted($this->detailed($query), $sort, $direction)->paginate($perPage, ['*'], 'page', max(1, $page), $counts[$tab]);
        $shown = $this->shown();
        $extras = $this->extras->only($shown)->keys()->all();
        $may = $this->may();

        return [
            'tabs' => $counts,
            'left' => $this->sum($query, 'outstanding_amount', self::OWES),
            'own' => array_values(array_intersect(self::OWN, $shown)),
            'columns' => $this->columns($extras),
            'rows' => collect($paginator->items())->map(fn (Document $i) => $this->row($i, $extras, $may))->all(),
            'total' => $counts[$tab], 'page' => $paginator->currentPage(), 'perPage' => $perPage, 'lastPage' => $paginator->lastPage(),
        ];
    }

    /** Every invoice found, not only the page on screen, with the columns on screen. Amounts stay exact. */
    public function export(string $tab, ?string $search, array $filters, ?string $sort, string $direction): ReportResult
    {
        $shown = $this->shown();
        $extras = $this->extras->only($shown);
        $has = fn (string $key) => in_array($key, $shown, true);
        $amounts = $has('grand_total') || $has('outstanding_amount');
        $columns = array_values(array_filter([
            ['key' => 'name', 'label' => __('Invoice')], ['key' => 'date', 'label' => __('Date')], ['key' => 'customer', 'label' => __('Customer')],
            $has('due_date') ? ['key' => 'due', 'label' => __('Due')] : null,
            $amounts ? ['key' => 'currency', 'label' => __('Currency')] : null,
            $has('grand_total') ? ['key' => 'total', 'label' => __('Total')] : null,
            $has('outstanding_amount') ? ['key' => 'left', 'label' => __('Left to pay')] : null,
            $has('status') ? ['key' => 'status', 'label' => __('Status')] : null,
            ...$extras->map(fn (DocField $f) => ['key' => 'x_'.$f->fieldname, 'label' => $f->displayLabel()])->values(),
        ]));
        $rows = [];
        foreach ($this->sorted($this->detailed($this->only($this->found($search, $filters), $tab)), $sort, $direction)->cursor() as $invoice) {
            $row = ['name' => $invoice->name, 'date' => Carbon::parse($invoice->posting_date)->toDateString(), 'customer' => $this->list->value($invoice, 'customer_id'),
                'due' => $this->due($invoice), 'currency' => $invoice->currency_code, 'total' => (string) $invoice->grand_total,
                'left' => $this->owes($invoice) ? (string) $invoice->outstanding_amount : '0', 'status' => self::statusLabel($this->status($invoice))];
            foreach ($extras->keys() as $key) {
                $value = $this->list->value($invoice, $key);
                $row['x_'.$key] = is_bool($value) ? ($value ? __('Yes') : __('No')) : $value;
            }
            $rows[] = $row;
        }

        return new ReportResult($columns, $rows);
    }

    /** @return array{0: string, 1: list<string>} */
    protected function condition(string $tab): array
    {
        return match ($tab) {
            'collect' => [self::OWES, []],
            'late' => [self::OWES.' and '.self::NEXT_DUE.' < ?', [$this->today]],
            'drafts' => ['sales_invoices.docstatus = 0', []],
            'review' => [self::REVIEW, []],
            'paid' => ['sales_invoices.docstatus = 1 and sales_invoices.outstanding_amount <= 0', []],
            'cancelled' => ['sales_invoices.docstatus = 2', []],
            default => ['true', []],
        };
    }

    private function detailed(Builder $query): Builder
    {
        return $this->withCurrency($query)
            ->selectRaw('case when '.self::OWES.' then '.self::NEXT_DUE.' when sales_invoices.docstatus = 0 then sales_invoices.due_date end as next_due');
    }

    private function sorted(Builder $query, ?string $sort, string $direction): Builder
    {
        // By the due date on screen; those with none (paid, cancelled) come last.
        if ($sort === 'due_date') {
            $query->orderByRaw('next_due '.($direction === 'desc' ? 'desc' : 'asc').' nulls last');
            $sort = null;
        }

        return $this->list->sorted($query, $sort, $direction);
    }

    /** @return array{write: bool, receive: bool, review: bool} */
    private function may(): array
    {
        $permissions = app(Permissions::class);

        return ['write' => $permissions->can($this->user, $this->docType, PermissionType::Write),
            'receive' => $permissions->can($this->user, DocType::named('payment_entry'), PermissionType::Create),
            'review' => app(Approvals::class)->canApprove($this->user)];
    }

    /** @param  list<string>  $extras */
    private function row(Document $invoice, array $extras, array $may): array
    {
        $status = $this->status($invoice);
        $owes = $this->owes($invoice);
        $due = $this->due($invoice);
        $url = "/next/d/{$this->docType->name}/{$invoice->getKey()}";
        $money = fn (mixed $amount) => $invoice->currency_code.' '.Money::exact((string) $amount, (int) $invoice->currency_digits);
        $action = match (true) {
            $status === 'cancelled' => null,
            $status === 'draft' => $may['write'] ? ['name' => 'continue', 'url' => $url] : null,
            $status === 'review' && $may['review'] => ['name' => 'review', 'url' => $url],
            // Opens the invoice with the questions of "Add Payment".
            $owes => $may['receive'] ? ['name' => 'receive', 'url' => $url.'?do=addPayment'] : null,
            default => ['name' => 'print', 'url' => route('zanix.print', ['doctype' => $this->docType->name, 'id' => $invoice->getKey()], false)],
        };

        return ['id' => (int) $invoice->getKey(), 'url' => $url, 'name' => $invoice->name, 'date' => Carbon::parse($invoice->posting_date)->toDateString(),
            'customer' => $this->list->value($invoice, 'customer_id'), 'due' => $due,
            'lateDays' => $owes && $due !== null && $due < $this->today ? (int) Carbon::parse($due)->diffInDays(Carbon::parse($this->today)) : 0,
            'total' => $money($invoice->grand_total), 'left' => $owes ? $money($invoice->outstanding_amount) : null, 'status' => $status, 'action' => $action,
            'cells' => array_map(fn (string $key) => $this->list->value($invoice, $key), $extras)];
    }

    private function owes(Document $invoice): bool
    {
        return $invoice->docstatus === DocStatus::Submitted && bccomp((string) $invoice->outstanding_amount, '0', 3) > 0;
    }

    /** When the next payment is due; nothing once it is paid or cancelled. */
    private function due(Document $invoice): ?string
    {
        return $invoice->next_due ? Carbon::parse($invoice->next_due)->toDateString() : null;
    }

    private function status(Document $invoice): string
    {
        $owes = $this->owes($invoice);

        return match (true) {
            $invoice->docstatus === DocStatus::Cancelled => 'cancelled',
            $invoice->docstatus === DocStatus::Draft => 'draft',
            filled($invoice->pos_review) && ! $invoice->pos_reviewed_at => 'review',
            ! $owes => 'paid',
            ($due = $this->due($invoice)) !== null && $due < $this->today => 'late',
            $invoice->status === 'Partly Paid' => 'part',
            default => 'unpaid',
        };
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'cancelled' => __('Cancelled'), 'draft' => __('Draft'), 'review' => __('Needs review'), 'paid' => __('Paid'),
            'late' => __('Late'), 'part' => __('Part paid'), default => __('Not paid'),
        };
    }

    protected static function label(string $column): string
    {
        return match ($column) {
            'due_date' => __('Due'), 'grand_total' => __('Total'), 'outstanding_amount' => __('Left to pay'), default => __('Status'),
        };
    }
}
