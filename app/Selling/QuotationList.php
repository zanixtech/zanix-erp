<?php

namespace App\Selling;

use App\Documents\DocumentList;
use App\Forms\Input;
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

/** The quotation list in its own design (Aga, 2027-01-02): which offers wait for an answer, which ended, and what came of the others. */
final class QuotationList extends DesignedList
{
    public const TABS = ['all', 'drafts', 'waiting', 'yes', 'expired', 'no', 'done'];

    protected const OWN = ['valid_till', 'grand_total', 'status'];

    protected const MORE = ['territory_id', 'sales_person_id', 'refused_reason'];

    protected const PLACED = ['customer_id', 'posting_date', 'new_customer_name', 'valid_for'];

    /** An offer that ends within so many days says how many are left. */
    private const SOON = 5;

    private const OPEN = "quotations.docstatus = 1 and quotations.status = 'Open'";

    private readonly string $today;

    public function __construct(DocType $docType, User $user)
    {
        parent::__construct($docType, $user);
        $this->today = now()->toDateString();
    }

    /** @return list<Input> */
    public function filters(array $given): array
    {
        // The "Said no" tab and the column say why; a link made with it still works, and shows that it filters.
        return array_values(array_filter(parent::filters($given), fn (Input $i) => $i->name !== 'refused_reason' || filled($given[$i->name] ?? null)));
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
        $paginator = $this->list->sorted($this->detailed($query), $sort, $direction)->paginate($perPage, ['*'], 'page', max(1, $page), $counts[$tab]);
        $shown = $this->shown();
        $extras = $this->extras->only($shown)->keys()->all();
        $write = app(Permissions::class)->can($this->user, $this->docType, PermissionType::Write);
        [$waiting, $bindings] = $this->condition('waiting');

        return [
            'tabs' => $counts,
            // Whether there is any quotation at all: a company's first one gets a page that says how.
            'any' => $counts['all'] > 0 || $this->list->matching(null, [])->exists(),
            'sum' => $this->sum((clone $query)->whereRaw($waiting, $bindings), 'grand_total', 'true'),
            'own' => array_values(array_intersect(self::OWN, $shown)),
            'columns' => $this->columns($extras),
            'rows' => collect($paginator->items())->map(fn (Document $q) => $this->row($q, $extras, $write))->all(),
            'total' => $counts[$tab], 'page' => $paginator->currentPage(), 'perPage' => $perPage, 'lastPage' => $paginator->lastPage(),
        ];
    }

    public function export(string $tab, ?string $search, array $filters, ?string $sort, string $direction): ReportResult
    {
        $shown = $this->shown();
        $extras = $this->extras->only($shown);
        $has = fn (string $key) => in_array($key, $shown, true);
        $columns = array_values(array_filter([
            ['key' => 'name', 'label' => __('Quotation')], ['key' => 'date', 'label' => __('Date')], ['key' => 'customer', 'label' => __('Customer')],
            $has('valid_till') ? ['key' => 'until', 'label' => self::label('valid_till')] : null,
            $has('grand_total') ? ['key' => 'currency', 'label' => __('Currency')] : null,
            $has('grand_total') ? ['key' => 'total', 'label' => __('Total')] : null,
            $has('status') ? ['key' => 'status', 'label' => __('Status')] : null,
            $has('status') ? ['key' => 'about', 'label' => __('Invoice, order or reason')] : null,
            ...$extras->map(fn (DocField $f) => ['key' => 'x_'.$f->fieldname, 'label' => $f->displayLabel()])->values(),
        ]));
        $rows = [];
        foreach ($this->list->sorted($this->detailed($this->only($this->found($search, $filters), $tab)), $sort, $direction)->cursor() as $quotation) {
            $row = ['name' => $quotation->name, 'date' => Carbon::parse($quotation->posting_date)->toDateString(), 'customer' => $this->customer($quotation),
                'until' => $this->until($quotation), 'currency' => $quotation->currency_code, 'total' => (string) $quotation->grand_total,
                'status' => self::statusLabel($this->status($quotation)), 'about' => $this->about($quotation)];
            foreach ($extras->keys() as $key) {
                $value = $this->list->value($quotation, $key);
                $row['x_'.$key] = is_bool($value) ? ($value ? __('Yes') : __('No')) : $value;
            }
            $rows[] = $row;
        }

        return new ReportResult($columns, $rows);
    }

    protected function alsoFinds(Builder $query, string $like): Builder
    {
        return $query->orWhere('quotations.new_customer_name', 'ilike', $like)->orWhere('quotations.new_customer_phone', 'ilike', $like);
    }

    /** @return array{0: string, 1: list<string>} */
    protected function condition(string $tab): array
    {
        return match ($tab) {
            'drafts' => ['quotations.docstatus = 0', []],
            'waiting' => [self::OPEN.' and (quotations.valid_till is null or quotations.valid_till >= ?)', [$this->today]],
            'expired' => [self::OPEN.' and quotations.valid_till < ?', [$this->today]],
            'yes' => ["quotations.docstatus = 1 and quotations.status = 'Said Yes'", []],
            'no' => ["quotations.docstatus = 1 and quotations.status = 'Said No'", []],
            'done' => ["quotations.docstatus = 1 and quotations.status = 'Ordered'", []],
            default => ['true', []],
        };
    }

    /** With the invoice or order made from it. */
    private function detailed(Builder $query): Builder
    {
        $made = fn (string $type) => "(select d.name from {$type}s d join {$type}_items r on r.parent_type = '{$type}' and r.parent_id = d.id join quotation_items q on q.id = r.quotation_detail_id"
            ." where q.parent_type = 'quotation' and q.parent_id = quotations.id and d.docstatus = 1 order by d.id limit 1) as {$type}_name";

        return $this->withCurrency($query)->selectRaw($made('sales_invoice'))->selectRaw($made('sales_order'));
    }

    private function status(Document $quotation): string
    {
        $state = QuotationScreen::state($quotation);

        return $state === 'done' ? ($quotation->sales_invoice_name ? 'invoiced' : 'ordered') : $state;
    }

    private function customer(Document $quotation): ?string
    {
        return $quotation->customer_id ? $this->list->value($quotation, 'customer_id') : $quotation->new_customer_name;
    }

    private function until(Document $quotation): ?string
    {
        return $quotation->valid_till ? Carbon::parse($quotation->valid_till)->toDateString() : null;
    }

    /** What stands under the status: what was made from it, or why they refused. */
    private function about(Document $quotation): ?string
    {
        return match ($this->status($quotation)) {
            'invoiced' => $quotation->sales_invoice_name,
            'ordered' => $quotation->sales_order_name,
            'no' => $quotation->refused_reason ? __($quotation->refused_reason) : null,
            default => null,
        };
    }

    /** @param  list<string>  $extras */
    private function row(Document $quotation, array $extras, bool $write): array
    {
        $url = "/next/d/quotation/{$quotation->getKey()}";
        $status = $this->status($quotation);
        $until = $this->until($quotation);
        $days = $status === 'waiting' && $until !== null ? (int) Carbon::parse($this->today)->diffInDays(Carbon::parse($until)) : null;
        $step = ['draft' => 'continue', 'waiting' => 'answer', 'yes' => 'invoice', 'expired' => 'renew'][$status] ?? null;

        return ['id' => (int) $quotation->getKey(), 'url' => $url, 'name' => $quotation->name, 'date' => Carbon::parse($quotation->posting_date)->toDateString(),
            'customer' => $this->customer($quotation), 'until' => $until, 'daysLeft' => $days !== null && $days <= self::SOON ? $days : null,
            'total' => $quotation->currency_code.' '.Money::exact((string) $quotation->grand_total, (int) $quotation->currency_digits),
            'status' => $status, 'about' => $this->about($quotation), 'action' => $step && $write ? ['name' => $step, 'url' => $url] : null,
            'cells' => array_map(fn (string $key) => $this->list->value($quotation, $key), $extras)];
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'draft' => __('Draft'), 'waiting' => __('Waiting'), 'yes' => __('Said yes'), 'expired' => __('Expired'), 'no' => __('Said no'),
            'invoiced' => __('Invoiced'), 'ordered' => __('Ordered'), default => __('Cancelled'),
        };
    }

    protected static function label(string $column): string
    {
        return match ($column) {
            'valid_till' => __('Good until'), 'grand_total' => __('Total'), default => __('Status'),
        };
    }
}
