<?php

namespace App\Selling;

use App\Documents\DocumentList;
use App\Forms\Input;
use App\Metadata\FieldType;
use App\Models\Company;
use App\Models\DocField;
use App\Models\DocType;
use App\Models\User;
use App\Printing\Money;
use App\Reports\ReportResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A document list in its own design (Aga, 2027-01-02: sales invoices, sales returns): tabs with how many each holds, a
 * total, the user's own columns and the next step on every row. What may be seen, searched and filtered stays DocumentList's.
 */
abstract class DesignedList
{
    /** The design's own columns; the document and its customer always show. */
    protected const OWN = [];

    /** Other columns anyone can turn on, beside those an administrator put in the list. */
    protected const MORE = [];

    /** Shown by the design itself, so never offered as a column. */
    protected const PLACED = ['customer_id', 'posting_date'];

    public const TABS = ['all'];

    /** @var Collection<string, DocField> */
    protected readonly Collection $extras;

    protected readonly DocumentList $list;

    protected readonly string $table;

    public function __construct(protected readonly DocType $docType, protected readonly User $user)
    {
        $companies = Company::query()->count() > 1;
        $this->table = $docType->table_name;
        $this->extras = $docType->dataFields()->filter(fn (DocField $f) => ! $f->is_hidden && $f->fieldtype->hasColumn()
            && ! in_array($f->fieldname, [...static::OWN, ...static::PLACED], true)
            && ($f->in_list_view || in_array($f->fieldname, static::MORE, true) || ($companies && $f->fieldname === 'company_id')))->toBase()->keyBy('fieldname');
        $this->list = new DocumentList($docType, $user, $this->extras->keys()->all());
    }

    /** @return array{0: string, 1: list<string>} what a tab holds, as SQL on the doc type's table */
    abstract protected function condition(string $tab): array;

    abstract protected static function label(string $column): string;

    /** @return list<array{key: string, label: string, on: bool}> what "Choose columns" offers */
    public function choices(): array
    {
        $on = $this->shown();

        return [
            ...array_map(fn (string $key) => ['key' => $key, 'label' => static::label($key), 'on' => in_array($key, $on, true)], static::OWN),
            ...$this->extras->map(fn (DocField $f) => ['key' => $f->fieldname, 'label' => $f->displayLabel(), 'on' => in_array($f->fieldname, $on, true)])->values()->all(),
        ];
    }

    /** @param  list<string>|null  $keys  null: the standard columns again */
    public function choose(?array $keys): void
    {
        $chosen = $this->user->list_columns ?? [];
        unset($chosen[$this->docType->name]);
        if ($keys !== null) {
            $chosen[$this->docType->name] = array_values(array_intersect([...static::OWN, ...$this->extras->keys()], $keys));
        }
        $this->user->forceFill(['list_columns' => $chosen ?: null])->save();
    }

    /** @return list<Input> */
    public function filters(array $given): array
    {
        $currencies = DB::table('currencies')->whereExists(fn ($q) => $q->from($this->table)->whereColumn($this->table.'.currency_id', 'currencies.id'))->orderBy('code')->pluck('code', 'id')->all();
        $first = [Input::date('posting_date__from', __('From')), Input::date('posting_date__until', __('To')),
            ...(count($currencies) > 1 ? [Input::select('currency_id', __('Currency'), $currencies)] : [])];
        $placed = array_map(fn (Input $i) => $i->name, $first);

        // The tabs say what the two statuses did; a link made with them still works, and shows that it filters.
        return [...$first, ...array_values(array_filter($this->list->filters(), fn (Input $i) => ! in_array($i->name, $placed, true)
            && (! in_array($i->name, ['docstatus', 'status'], true) || filled($given[$i->name] ?? null))))];
    }

    /** Every document found, not only the page on screen, with the columns on screen. Amounts stay exact. */
    abstract public function export(string $tab, ?string $search, array $filters, ?string $sort, string $direction): ReportResult;

    /** What the search and the filters leave, in every tab. */
    protected function found(?string $search, array $filters): Builder
    {
        $query = $this->list->matching($search, $filters, fn (Builder $q, string $like) => $this->alsoFinds($q->orWhereIn($this->table.'.customer_id',
            DB::table('customers')->select('id')->where(fn ($c) => $c->where('customer_name', 'ilike', $like)->orWhere('name', 'ilike', $like)->orWhere('phone', 'ilike', $like))), $like));

        return $query->when(filled($filters['currency_id'] ?? null), fn ($q) => $q->where($this->table.'.currency_id', (int) $filters['currency_id']));
    }

    /** More the search finds, besides the document's own fields and its customer. */
    protected function alsoFinds(Builder $query, string $like): Builder
    {
        return $query;
    }

    /** @return array<string, int> */
    protected function counts(Builder $found): array
    {
        $all = (clone $found)->toBase()->reorder()->select(DB::raw('count(*) as "all"'));
        foreach (array_slice(static::TABS, 1) as $name) {
            [$sql, $bindings] = $this->condition($name);
            $all->selectRaw("count(*) filter (where {$sql}) as \"{$name}\"", $bindings);
        }

        return array_map('intval', (array) $all->first());
    }

    protected function only(Builder $query, string $tab): Builder
    {
        return $tab === 'all' ? $query : (clone $query)->whereRaw(...$this->condition($tab));
    }

    /**
     * @param  string  $column  a column, or an amount worked out from several, as SQL
     * @return list<array{code: string, amount: string}> its sum, one amount per currency
     */
    protected function sum(Builder $query, string $column, string $where): array
    {
        $column = preg_match('/^\w+$/', $column) ? $this->table.'.'.$column : $column;

        return (clone $query)->toBase()->reorder()->whereRaw($where)->join('currencies as c', 'c.id', '=', $this->table.'.currency_id')
            ->groupBy('c.id', 'c.code', 'c.fraction_digits')->orderByDesc(DB::raw('count(*)'))->orderBy('c.code')
            ->select([DB::raw("sum({$column}) as amount"), 'c.code', 'c.fraction_digits'])->get()
            ->map(fn ($l) => ['code' => $l->code, 'amount' => Money::exact((string) $l->amount, (int) $l->fraction_digits)])->all();
    }

    protected function withCurrency(Builder $query): Builder
    {
        return (clone $query)->leftJoin('currencies as cur', 'cur.id', '=', $this->table.'.currency_id')->addSelect('cur.code as currency_code', 'cur.fraction_digits as currency_digits');
    }

    /** @param  list<string>  $extras */
    protected function columns(array $extras): array
    {
        return array_map(fn (string $key) => ['key' => $key, 'label' => $this->extras[$key]->displayLabel(), 'number' => in_array($this->extras[$key]->fieldtype, [FieldType::Int, FieldType::Float, FieldType::Currency], true)], $extras);
    }

    /** @return list<string> */
    protected function shown(): array
    {
        $chosen = $this->user->list_columns[$this->docType->name] ?? null;
        if (is_array($chosen)) {
            return $chosen;
        }
        $territories = DB::table('customers')->whereNotNull('territory_id')->exists();

        // To begin with: the design's, the company's own fields put in the list, and the territory where it is used.
        return [...static::OWN, ...$this->extras->filter(fn (DocField $f) => $f->in_list_view && ($f->is_custom || ($f->fieldname === 'territory_id' && $territories)))->keys()->all()];
    }
}
