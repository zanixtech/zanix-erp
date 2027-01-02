<?php

namespace App\Selling;

use App\Documents\DocumentList;
use App\Forms\Input;
use App\Metadata\DocStatus;
use App\Metadata\FieldType;
use App\Models\Company;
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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The sales invoice list in its own design (Aga, 2027-01-02): tabs with how many invoices each holds, what is
 * left to collect, and the next step on every row. What may be seen, searched and filtered stays DocumentList's.
 */
final class SalesInvoiceList
{
    public const TABS = ['all', 'collect', 'late', 'drafts', 'review', 'paid', 'cancelled'];

    /** The design's own columns; the invoice and its customer always show. */
    private const OWN = ['due_date', 'grand_total', 'outstanding_amount', 'status'];

    /** Other columns anyone can turn on, beside those an administrator put in the list. */
    private const MORE = ['territory_id', 'sales_person_id', 'delivery_van_id', 'set_warehouse_id'];

    private const OWES = 'sales_invoices.docstatus = 1 and sales_invoices.outstanding_amount > 0';

    /**
     * The oldest payment not made yet; a sale in parts is late as soon as one part is. Parts that don't add up to what
     * is owed (imported invoices) are not used, and without a due date it is owed from its date: as on Home (HomeFigures).
     */
    private const NEXT_DUE = "coalesce((select min(s.due_date) from payment_schedules s where s.parent_type = 'sales_invoice' and s.parent_id = sales_invoices.id and s.outstanding > 0 having sum(s.outstanding) = sales_invoices.outstanding_amount), sales_invoices.due_date, sales_invoices.posting_date)";

    private const REVIEW = 'sales_invoices.docstatus = 1 and sales_invoices.pos_review is not null and sales_invoices.pos_reviewed_at is null';

    /** @var Collection<string, DocField> */
    private readonly Collection $extras;

    private readonly DocumentList $list;

    private readonly string $today;

    public function __construct(private readonly DocType $docType, private readonly User $user)
    {
        $companies = Company::query()->count() > 1;
        $this->extras = $docType->dataFields()->filter(fn (DocField $f) => ! $f->is_hidden && $f->fieldtype->hasColumn()
            && ! in_array($f->fieldname, [...self::OWN, 'customer_id', 'posting_date'], true)
            && ($f->in_list_view || in_array($f->fieldname, self::MORE, true) || ($companies && $f->fieldname === 'company_id')))->toBase()->keyBy('fieldname');
        $this->list = new DocumentList($docType, $user, $this->extras->keys()->all());
        $this->today = now()->toDateString();
    }

    /** @return list<array{key: string, label: string, on: bool}> what "Choose columns" offers */
    public function choices(): array
    {
        $on = $this->shown();

        return [
            ...array_map(fn (string $key) => ['key' => $key, 'label' => self::label($key), 'on' => in_array($key, $on, true)], self::OWN),
            ...$this->extras->map(fn (DocField $f) => ['key' => $f->fieldname, 'label' => $f->displayLabel(), 'on' => in_array($f->fieldname, $on, true)])->values()->all(),
        ];
    }

    /** @param  list<string>|null  $keys  null: the standard columns again */
    public function choose(?array $keys): void
    {
        $chosen = $this->user->list_columns ?? [];
        unset($chosen[$this->docType->name]);
        if ($keys !== null) {
            $chosen[$this->docType->name] = array_values(array_intersect([...self::OWN, ...$this->extras->keys()], $keys));
        }
        $this->user->forceFill(['list_columns' => $chosen ?: null])->save();
    }

    /** @return list<Input> */
    public function filters(array $given): array
    {
        $currencies = DB::table('currencies')->whereExists(fn ($q) => $q->from('sales_invoices')->whereColumn('sales_invoices.currency_id', 'currencies.id'))->orderBy('code')->pluck('code', 'id')->all();
        $first = [Input::date('posting_date__from', __('From')), Input::date('posting_date__until', __('To')),
            ...(count($currencies) > 1 ? [Input::select('currency_id', __('Currency'), $currencies)] : [])];
        $placed = array_map(fn (Input $i) => $i->name, $first);

        // The tabs say what the two statuses did; a link made with them still works, and shows that it filters.
        return [...$first, ...array_values(array_filter($this->list->filters(), fn (Input $i) => ! in_array($i->name, $placed, true)
            && (! in_array($i->name, ['docstatus', 'status'], true) || filled($given[$i->name] ?? null))))];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function page(string $tab, ?string $search, array $filters, ?string $sort, string $direction, int $page, int $perPage): array
    {
        $found = $this->found($search, $filters);
        $all = (clone $found)->toBase()->reorder()->select(DB::raw('count(*) as "all"'));
        foreach (array_slice(self::TABS, 1) as $name) {
            [$sql, $bindings] = $this->condition($name);
            $all->selectRaw("count(*) filter (where {$sql}) as \"{$name}\"", $bindings);
        }
        $counts = array_map('intval', (array) $all->first());

        $query = $this->only($found, $tab);
        $left = (clone $query)->toBase()->reorder()->whereRaw(self::OWES)->join('currencies as c', 'c.id', '=', 'sales_invoices.currency_id')
            ->groupBy('c.id', 'c.code', 'c.fraction_digits')->orderByDesc(DB::raw('count(*)'))->orderBy('c.code')
            ->select([DB::raw('sum(sales_invoices.outstanding_amount) as amount'), 'c.code', 'c.fraction_digits'])->get();

        $perPage = in_array($perPage, DocumentList::PAGE_SIZES, true) ? $perPage : DocumentList::PAGE_SIZES[0];
        $paginator = $this->sorted($this->detailed($query), $sort, $direction)->paginate($perPage, ['*'], 'page', max(1, $page), $counts[$tab]);
        $shown = $this->shown();
        $extras = $this->extras->only($shown)->keys()->all();
        $may = $this->may();

        return [
            'tabs' => $counts,
            'left' => $left->map(fn ($l) => ['code' => $l->code, 'amount' => Money::exact((string) $l->amount, (int) $l->fraction_digits)])->all(),
            'own' => array_values(array_intersect(self::OWN, $shown)),
            'columns' => array_map(fn (string $key) => ['key' => $key, 'label' => $this->extras[$key]->displayLabel(), 'number' => in_array($this->extras[$key]->fieldtype, [FieldType::Int, FieldType::Float, FieldType::Currency], true)], $extras),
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

    /** What the search and the filters leave, in every tab. */
    private function found(?string $search, array $filters): Builder
    {
        $query = $this->list->matching($search, $filters, fn (Builder $q, string $like) => $q->orWhereIn('sales_invoices.customer_id',
            DB::table('customers')->select('id')->where(fn ($c) => $c->where('customer_name', 'ilike', $like)->orWhere('name', 'ilike', $like)->orWhere('phone', 'ilike', $like))));

        return $query->when(filled($filters['currency_id'] ?? null), fn ($q) => $q->where('sales_invoices.currency_id', (int) $filters['currency_id']));
    }

    private function only(Builder $query, string $tab): Builder
    {
        return $tab === 'all' ? $query : (clone $query)->whereRaw(...$this->condition($tab));
    }

    /** @return array{0: string, 1: list<string>} */
    private function condition(string $tab): array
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
        return (clone $query)->leftJoin('currencies as cur', 'cur.id', '=', 'sales_invoices.currency_id')->addSelect('cur.code as currency_code', 'cur.fraction_digits as currency_digits')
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

    /** @return list<string> */
    private function shown(): array
    {
        $chosen = $this->user->list_columns[$this->docType->name] ?? null;
        if (is_array($chosen)) {
            return $chosen;
        }
        $territories = DB::table('customers')->whereNotNull('territory_id')->exists();

        // To begin with: the design's, the company's own fields put in the list, and the territory where it is used.
        return [...self::OWN, ...$this->extras->filter(fn (DocField $f) => $f->in_list_view && ($f->is_custom || ($f->fieldname === 'territory_id' && $territories)))->keys()->all()];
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

    private static function label(string $column): string
    {
        return match ($column) {
            'due_date' => __('Due'), 'grand_total' => __('Total'), 'outstanding_amount' => __('Left to pay'), default => __('Status'),
        };
    }
}
