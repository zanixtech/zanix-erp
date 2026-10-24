<?php

namespace App\Api;

use App\Metadata\FieldType;
use App\Models\DocField;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * List queries for the API, always bounded and indexed (spec §3):
 *   ?filter[status]=Paid&filter[posting_date][gte]=2026-01-01&filter[company_id][in]=1,2
 *   ?search=jaff  ?sort=-posting_date  ?per_page=50&page=2
 * Filters and sorting only work on indexed fields, so lists stay fast at 500K+ rows.
 */
class DocumentQuery
{
    public const MAX_PER_PAGE = 100;

    private const OPERATORS = ['eq' => '=', 'ne' => '!=', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='];

    public function __construct(private readonly Permissions $permissions) {}

    public function build(DocType $docType, Request $request, User $user): Builder
    {
        $table = $docType->table_name;
        $query = $this->permissions->scope(Document::for($docType)->newQuery()->select("{$table}.*"), $docType, $user);

        foreach ((array) $request->query('filter', []) as $fieldname => $condition) {
            $field = $this->filterable($docType, (string) $fieldname, 'filter');
            $conditions = is_array($condition) ? $condition : ['eq' => $condition];

            foreach ($conditions as $operator => $value) {
                $column = "{$table}.{$field}";
                match (true) {
                    $operator === 'in' => $query->whereIn($column, array_filter(explode(',', (string) $value), 'strlen')),
                    $operator === 'null' => filter_var($value, FILTER_VALIDATE_BOOL) ? $query->whereNull($column) : $query->whereNotNull($column),
                    isset(self::OPERATORS[$operator]) => $query->where($column, self::OPERATORS[$operator], $value),
                    default => throw ValidationException::withMessages(["filter.{$fieldname}" => __('Unknown filter ":operator". Use one of: :operators.', [
                        'operator' => $operator, 'operators' => implode(', ', [...array_keys(self::OPERATORS), 'in', 'null']),
                    ])]),
                };
            }
        }

        if (filled($search = $request->query('search'))) {
            $columns = $docType->dataFields()->filter(fn (DocField $f) => $f->in_search || $f->fieldname === $docType->title_field)->pluck('fieldname')->all();
            if ($docType->hasNameColumn()) {
                $columns[] = 'name';
            }
            $query->where(function ($q) use ($columns, $search, $table) {
                foreach ($columns as $column) {
                    $q->orWhere("{$table}.{$column}", 'ilike', '%'.addcslashes((string) $search, '%_\\').'%');
                }
            });
        }

        foreach (array_filter(explode(',', (string) $request->query('sort', '-id'))) as $sort) {
            $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
            $fieldname = ltrim($sort, '-');
            $column = in_array($fieldname, ['id', 'name', 'created_at', 'updated_at'], true) ? $fieldname : $this->filterable($docType, $fieldname, 'sort');
            $query->orderBy("{$table}.{$column}", $direction);
        }

        return $query;
    }

    public function perPage(Request $request): int
    {
        return max(1, min(self::MAX_PER_PAGE, (int) $request->query('per_page', 25)));
    }

    private function filterable(DocType $docType, string $fieldname, string $param): string
    {
        $field = $docType->field($fieldname);

        if (! $field || ! $field->fieldtype->hasColumn() || $field->is_archived) {
            throw ValidationException::withMessages([$param => __(':doctype has no field ":field".', ['doctype' => $docType->displayLabel(), 'field' => $fieldname])]);
        }

        if (! $field->is_indexed && $field->fieldtype !== FieldType::Link) {
            throw ValidationException::withMessages([$param => __('":field" can\'t be used to filter or sort because it has no index (that keeps big lists fast). An administrator can turn on "Use as filter" for it under Customize form.', ['field' => $fieldname])]);
        }

        return $fieldname;
    }
}
