<?php

namespace App\Selling;

use App\Documents\DocumentList;
use App\Documents\DocumentUrls;
use App\Forms\Input;
use App\Metadata\DocStatus;
use App\Models\DocField;
use App\Models\DocType;
use App\Models\Document;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Printing\Money;
use App\Reports\ReportResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** The sales return list in its own design (Aga, 2027-01-02): which sale it is for, and whether money was given back. */
final class SalesReturnList extends DesignedList
{
    public const TABS = ['all', 'drafts', 'debt', 'given', 'cancelled'];

    protected const OWN = ['return_against_id', 'grand_total', 'refund_mode', 'status'];

    protected const MORE = ['territory_id', 'return_reason', 'set_warehouse_id', 'goods_condition'];

    private const WITH = 'with';

    private const WITHOUT = 'without';

    /** @return list<Input> */
    public function filters(array $given): array
    {
        $receipt = Input::select('receipt', __('Receipt'), [self::WITH => __('With an invoice'), self::WITHOUT => __('No receipt')]);
        $filters = array_values(array_filter(parent::filters($given), fn (Input $i) => ! in_array($i->name, ['without_receipt', 'refund_mode'], true) || filled($given[$i->name] ?? null)));
        array_splice($filters, 2, 0, [$receipt]);

        return $filters;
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
        $permissions = app(Permissions::class);
        $write = $permissions->can($this->user, $this->docType, PermissionType::Write);
        $invoices = $permissions->can($this->user, DocType::named('sales_invoice'), PermissionType::Read);

        return [
            'tabs' => $counts,
            // Whether there is any return at all: a company's first one gets a page that says how.
            'any' => $counts['all'] > 0 || $this->list->matching(null, [])->exists(),
            'sum' => $this->sum($query, 'grand_total', 'sales_returns.docstatus = 1'),
            'own' => array_values(array_intersect(self::OWN, $shown)),
            'columns' => $this->columns($extras),
            'rows' => collect($paginator->items())->map(fn (Document $r) => $this->row($r, $extras, $write, $invoices))->all(),
            'total' => $counts[$tab], 'page' => $paginator->currentPage(), 'perPage' => $perPage, 'lastPage' => $paginator->lastPage(),
        ];
    }

    public function export(string $tab, ?string $search, array $filters, ?string $sort, string $direction): ReportResult
    {
        $shown = $this->shown();
        $extras = $this->extras->only($shown);
        $has = fn (string $key) => in_array($key, $shown, true);
        $columns = array_values(array_filter([
            ['key' => 'name', 'label' => __('Return')], ['key' => 'date', 'label' => __('Date')], ['key' => 'customer', 'label' => __('Customer')],
            $has('return_against_id') ? ['key' => 'for', 'label' => self::label('return_against_id')] : null,
            $has('grand_total') ? ['key' => 'currency', 'label' => __('Currency')] : null,
            $has('grand_total') ? ['key' => 'total', 'label' => __('Total')] : null,
            $has('refund_mode') ? ['key' => 'money', 'label' => self::label('refund_mode')] : null,
            $has('status') ? ['key' => 'status', 'label' => __('Status')] : null,
            ...$extras->map(fn (DocField $f) => ['key' => 'x_'.$f->fieldname, 'label' => $f->displayLabel()])->values(),
        ]));
        $rows = [];
        foreach ($this->list->sorted($this->detailed($this->only($this->found($search, $filters), $tab)), $sort, $direction)->cursor() as $return) {
            $row = ['name' => $return->name, 'date' => Carbon::parse($return->posting_date)->toDateString(), 'customer' => $this->list->value($return, 'customer_id'),
                'for' => $return->invoice_name ?? __('No receipt'), 'currency' => $return->currency_code, 'total' => (string) $return->grand_total,
                'money' => $this->givesBack($return) ? __('Given back') : __('Off their debt'), 'status' => $return->docstatus->label()];
            foreach ($extras->keys() as $key) {
                $value = $this->list->value($return, $key);
                $row['x_'.$key] = is_bool($value) ? ($value ? __('Yes') : __('No')) : $value;
            }
            $rows[] = $row;
        }

        return new ReportResult($columns, $rows);
    }

    protected function found(?string $search, array $filters): Builder
    {
        $receipt = $filters['receipt'] ?? null;

        return parent::found($search, $filters)->when(in_array($receipt, [self::WITH, self::WITHOUT], true), fn ($q) => $q->where('sales_returns.without_receipt', $receipt === self::WITHOUT));
    }

    protected function alsoFinds(Builder $query, string $like): Builder
    {
        return $query->orWhereIn('sales_returns.return_against_id', DB::table('sales_invoices')->select('id')->where('name', 'ilike', $like));
    }

    /** @return array{0: string, 1: list<string>} */
    protected function condition(string $tab): array
    {
        return match ($tab) {
            'drafts' => ['sales_returns.docstatus = 0', []],
            'debt' => ['sales_returns.docstatus = 1 and sales_returns.refunded_amount <= 0', []],
            'given' => ['sales_returns.docstatus = 1 and sales_returns.refunded_amount > 0', []],
            'cancelled' => ['sales_returns.docstatus = 2', []],
            default => ['true', []],
        };
    }

    private function detailed(Builder $query): Builder
    {
        return $this->withCurrency($query)->leftJoin('sales_invoices as inv', 'inv.id', '=', 'sales_returns.return_against_id')->addSelect('inv.name as invoice_name');
    }

    /** Money goes back to the customer: what was posted, or for a draft what was chosen. */
    private function givesBack(Document $return): bool
    {
        return $return->docstatus === DocStatus::Draft ? $return->refund_mode === 'Refund' : bccomp((string) $return->refunded_amount, '0', 3) > 0;
    }

    /** @param  list<string>  $extras */
    private function row(Document $return, array $extras, bool $write, bool $invoices): array
    {
        $url = "/next/d/sales_return/{$return->getKey()}";
        $draft = $return->docstatus === DocStatus::Draft;

        return ['id' => (int) $return->getKey(), 'url' => $url, 'name' => $return->name, 'date' => Carbon::parse($return->posting_date)->toDateString(),
            'customer' => $this->list->value($return, 'customer_id'),
            'invoice' => $return->invoice_name ? ['name' => $return->invoice_name, 'url' => $invoices ? DocumentUrls::edit('sales_invoice', $return->return_against_id) : null] : null,
            'total' => $return->currency_code.' '.Money::exact((string) $return->grand_total, (int) $return->currency_digits),
            'money' => $this->givesBack($return) ? 'given' : 'debt',
            'status' => $draft ? 'draft' : ($return->docstatus === DocStatus::Cancelled ? 'cancelled' : 'submitted'),
            'action' => match (true) {
                $draft => $write ? ['name' => 'continue', 'url' => $url] : null,
                $return->docstatus === DocStatus::Submitted => ['name' => 'print', 'url' => route('zanix.print', ['doctype' => 'sales_return', 'id' => $return->getKey()], false)],
                default => null,
            },
            'cells' => array_map(fn (string $key) => $this->list->value($return, $key), $extras)];
    }

    protected static function label(string $column): string
    {
        return match ($column) {
            'return_against_id' => __('For invoice'), 'grand_total' => __('Total'), 'refund_mode' => __('The money'), default => __('Status'),
        };
    }
}
