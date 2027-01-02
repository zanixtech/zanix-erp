<?php

namespace App\Documents;

use App\Forms\Input;
use App\Metadata\DataTranslations;
use App\Metadata\DocStatus;
use App\Metadata\FieldType;
use App\Models\DocField;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Printing\Money;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * The list of any doc type from its metadata (spec §3, §4.2), with no UI
 * framework in it: which fields show, search on "in search" fields, sorting
 * on indexed columns, filters on "in filter" fields, permissions and paging.
 * Linked records' titles come from one LEFT JOIN, not one query per row.
 */
final class DocumentList
{
    public const PAGE_SIZES = [25, 50, 100];

    /** @var array<string, array{0: string, 1: string}|false> */
    private array $translatedTitles = [];

    /** @var array<string, array<string, mixed>>|null */
    private ?array $byKey = null;

    /** @param  list<string>  $also  fields to show beside the listed ones */
    public function __construct(private readonly DocType $docType, private readonly User $user, private readonly array $also = []) {}

    /** @return list<DocField> the fields shown as columns */
    private function listedFields(): array
    {
        return $this->docType->dataFields()
            ->filter(fn (DocField $f) => ($f->in_list_view || $f->fieldname === $this->docType->title_field || in_array($f->fieldname, $this->also, true)) && ! $f->is_hidden)
            ->values()->all();
    }

    /** The records with each listed link's title as "{field}__title". */
    private function query(): Builder
    {
        $table = $this->docType->table_name;
        $query = Document::for($this->docType)->newQuery()->select("{$table}.*");

        foreach ($this->listedFields() as $field) {
            if ($field->fieldtype !== FieldType::Link || ! $target = DocType::byName($field->linkTarget())) {
                continue;
            }

            $alias = "link_{$field->fieldname}";
            $query->leftJoin("{$target->table_name} as {$alias}", "{$alias}.id", '=', "{$table}.{$field->fieldname}")
                ->addSelect("{$alias}.{$target->titleColumn()} as {$field->fieldname}__title");
        }

        return $query;
    }

    /**
     * The columns, in order.
     *
     * @return list<array{key: string, label: string, kind: string, sortable: bool, searchable: bool, field: ?DocField}>
     */
    public function columns(): array
    {
        $columns = [];
        if ($this->docType->hasNameColumn()) {
            $columns[] = ['key' => 'name', 'label' => __('ID'), 'kind' => 'text', 'sortable' => true, 'searchable' => true, 'field' => null];
        }
        if ($this->docType->is_submittable) {
            $columns[] = ['key' => 'docstatus', 'label' => __('Status'), 'kind' => 'status', 'sortable' => false, 'searchable' => false, 'field' => null];
        }
        foreach ($this->listedFields() as $field) {
            $kind = match ($field->fieldtype) {
                FieldType::Check => 'check',
                FieldType::Link => 'link',
                FieldType::Date => 'date',
                FieldType::Datetime => 'datetime',
                FieldType::Select => 'select',
                FieldType::Int, FieldType::Float, FieldType::Currency => 'number',
                default => 'text',
            };
            $columns[] = [
                'key' => $field->fieldname,
                'label' => $field->displayLabel(),
                'kind' => $kind,
                'sortable' => (bool) $field->is_indexed && $kind !== 'link',
                'searchable' => in_array($kind, ['text', 'select', 'date', 'datetime'], true) && ($field->in_search || $field->fieldname === $this->docType->title_field),
                'field' => $field,
            ];
        }

        return $columns;
    }

    /** @return list<Input> the list's filters, named as in the address */
    public function filters(): array
    {
        $filters = [];
        if ($this->docType->is_submittable) {
            $filters[] = Input::select('docstatus', __('Status'), collect(DocStatus::cases())->mapWithKeys(fn (DocStatus $s) => [$s->value => $s->label()])->all());
        }
        foreach ($this->docType->dataFields()->where('in_filter', true) as $field) {
            $label = $field->displayLabel();
            array_push($filters, ...match ($field->fieldtype) {
                FieldType::Select => [Input::select($field->fieldname, $label, collect($field->selectChoices())->map(fn ($choice) => __((string) $choice))->all())],
                FieldType::Check => [Input::select($field->fieldname, $label, ['1' => __('Yes'), '0' => __('No')])],
                FieldType::Link => [Input::link($field->fieldname, $label, (string) $field->linkTarget())],
                FieldType::Date, FieldType::Datetime => [
                    Input::date($field->fieldname.'__from', __(':field from', ['field' => $label])),
                    Input::date($field->fieldname.'__until', __(':field until', ['field' => $label])),
                ],
                default => [Input::text($field->fieldname, $label)],
            });
        }

        return $filters;
    }

    /**
     * One page of the list as a screen shows it.
     *
     * @param  array<string, mixed>  $filters  values by filter name
     * @return array{columns: list<array{key: string, label: string, kind: string, sortable: bool}>, rows: list<array{id: int, cells: list<mixed>}>, total: int, page: int, perPage: int, lastPage: int}
     */
    public function page(?string $search, array $filters, ?string $sort, string $direction, int $page, int $perPage): array
    {
        $columns = $this->columns();
        $query = $this->sorted($this->matching($search, $filters), $sort, $direction);

        $perPage = in_array($perPage, self::PAGE_SIZES, true) ? $perPage : self::PAGE_SIZES[0];
        $paginator = $query->paginate($perPage, page: max(1, $page));

        return [
            'columns' => array_map(fn (array $c) => ['key' => $c['key'], 'label' => $c['label'], 'kind' => $c['kind'], 'sortable' => $c['sortable']], $columns),
            'rows' => collect($paginator->items())->map(fn (Document $record) => [
                'id' => (int) $record->getKey(),
                'cells' => array_map(fn (array $c) => $this->cell($record, $c), $columns),
            ])->all(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'perPage' => $perPage,
            'lastPage' => $paginator->lastPage(),
        ];
    }

    /**
     * What the user may see that fits the search and the filters, each listed link with its title.
     *
     * @param  array<string, mixed>  $filters  values by filter name
     * @param  (Closure(Builder, string): mixed)|null  $also  finds more by the search (a pattern for ilike)
     */
    public function matching(?string $search, array $filters, ?Closure $also = null): Builder
    {
        $query = app(Permissions::class)->scope($this->query(), $this->docType, $this->user);
        $this->search($query, $this->columns(), trim((string) $search), $also);
        $this->filter($query, $filters);

        return $query;
    }

    /** By one of the sortable columns, otherwise the newest first. */
    public function sorted(Builder $query, ?string $sort, string $direction): Builder
    {
        $table = $this->docType->table_name;
        if (collect($this->columns())->contains(fn ($c) => $c['key'] === $sort && $c['sortable'])) {
            $query->orderBy("{$table}.{$sort}", $direction === 'desc' ? 'desc' : 'asc');
        }

        return $query->orderByDesc("{$table}.id");
    }

    /** One column of a record as the list shows it. */
    public function value(Document $record, string $key): mixed
    {
        $this->byKey ??= array_column($this->columns(), null, 'key');

        return isset($this->byKey[$key]) ? $this->cell($record, $this->byKey[$key]) : null;
    }

    /** Search the searchable columns (and translated titles), as the list does. */
    private function search(Builder $query, array $columns, string $search, ?Closure $also = null): void
    {
        if ($search === '') {
            return;
        }
        $table = $this->docType->table_name;
        $like = '%'.addcslashes($search, '%_\\').'%';

        $query->where(function (Builder $q) use ($columns, $table, $like, $search, $also) {
            $also && $also($q, $like);
            foreach ($columns as $c) {
                if (! $c['searchable']) {
                    continue;
                }
                $q->orWhere("{$table}.{$c['key']}", 'ilike', $like);
                if ($c['field']?->is_translatable) {
                    $q->orWhereIn("{$table}.id", app(DataTranslations::class)->matching($this->docType, $search));
                }
            }
        });
    }

    /** @param  array<string, mixed>  $values */
    private function filter(Builder $query, array $values): void
    {
        $table = $this->docType->table_name;
        $given = fn (string $name) => isset($values[$name]) && $values[$name] !== '' ? $values[$name] : null;

        if ($this->docType->is_submittable && ($status = $given('docstatus')) !== null) {
            $query->where("{$table}.docstatus", (int) $status);
        }
        foreach ($this->docType->dataFields()->where('in_filter', true) as $field) {
            $column = "{$table}.{$field->fieldname}";
            match ($field->fieldtype) {
                FieldType::Check => match ($given($field->fieldname)) {
                    '1', 1, true => $query->where($column, true),
                    '0', 0, false => $query->where(fn ($q) => $q->where($column, false)->orWhereNull($column)),
                    default => null,
                },
                FieldType::Date, FieldType::Datetime => $query
                    ->when($given($field->fieldname.'__from'), fn ($q, $v) => $q->whereDate($column, '>=', $v))
                    ->when($given($field->fieldname.'__until'), fn ($q, $v) => $q->whereDate($column, '<=', $v)),
                default => $query->when($given($field->fieldname), fn ($q, $v) => $q->where($column, $v)),
            };
        }
    }

    /** A cell as shown: amounts never rounded (spec §4.6), digits 0-9, titles in the user's language. */
    private function cell(Document $record, array $column): mixed
    {
        $value = $record->getAttribute($column['key']);

        return match ($column['kind']) {
            'status' => ($status = $value instanceof DocStatus ? $value : DocStatus::tryFrom((int) $value)) ? ['label' => $status->label(), 'color' => $status->color()] : null,
            'check' => (bool) $value,
            'link' => $this->linkTitle($record, $column['field']),
            'date' => $value instanceof CarbonInterface ? $value->toDateString() : ($value === null ? null : substr((string) $value, 0, 10)),
            'datetime' => $value instanceof CarbonInterface ? $value->format('Y-m-d H:i') : ($value === null ? null : substr((string) $value, 0, 16)),
            'select' => filled($value) ? __((string) $value) : null,
            'number' => $value === null || $value === '' ? null
                : ($column['field']->fieldtype === FieldType::Int ? number_format((int) $value) : Money::exact((string) $value, 0)),
            default => $column['field']?->is_translatable && $column['key'] === $this->docType->title_field
                ? (DataTranslations::map($this->docType->name, $column['key'])[(int) $record->getKey()] ?? $value)
                : ($value === null ? null : (string) $value),
        };
    }

    private function linkTitle(Document $record, DocField $field): ?string
    {
        $title = $record->getAttribute("{$field->fieldname}__title");
        // The linked doc type's translated title field, looked up once per column.
        $translated = $this->translatedTitles[$field->fieldname] ??= (function () use ($field) {
            $target = DocType::byName($field->linkTarget());
            $titleField = $target?->title_field ? $target->field($target->title_field) : null;

            return $titleField?->is_translatable ? [$target->name, $titleField->fieldname] : false;
        })();
        if ($translated && $record->getAttribute($field->fieldname)) {
            $title = DataTranslations::map(...$translated)[(int) $record->getAttribute($field->fieldname)] ?? $title;
        }

        return $title === null ? null : (string) $title;
    }
}
