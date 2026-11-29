<?php

namespace App\Filament\App\Documents;

use App\Metadata\DataTranslations;
use App\Metadata\DocStatus;
use App\Metadata\FieldType;
use App\Metadata\LinkOptions;
use App\Models\DocField;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The list view of any doc type from its metadata: paginated, searchable on
 * "in search" fields, sortable on indexed columns, filters on "in filter"
 * fields (spec §3, §4.2). Linked records' titles come from one LEFT JOIN, not
 * one query per row.
 */
class DocumentTable
{
    public static function configure(Table $table, DocType $docType, User $user): Table
    {
        $listed = self::listedFields($docType);

        return $table
            ->query(fn () => app(Permissions::class)->scope(self::query($docType, $listed), $docType, $user))
            ->columns(self::columns($docType, $listed))
            ->filters(self::filters($docType))
            ->defaultSort(fn (Builder $query) => $query->orderByDesc($docType->table_name.'.id'))
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->searchPlaceholder(__('Search :doctype', ['doctype' => $docType->displayLabel()]));
    }

    /** @return list<DocField> */
    private static function listedFields(DocType $docType): array
    {
        return $docType->dataFields()
            ->filter(fn (DocField $f) => ($f->in_list_view || $f->fieldname === $docType->title_field) && ! $f->is_hidden)
            ->values()->all();
    }

    /** @param list<DocField> $listed */
    private static function query(DocType $docType, array $listed): Builder
    {
        $table = $docType->table_name;
        $query = Document::for($docType)->newQuery()->select("{$table}.*");

        foreach ($listed as $field) {
            if ($field->fieldtype !== FieldType::Link || ! $target = DocType::query()->where('name', $field->linkTarget())->first()) {
                continue;
            }

            $alias = "link_{$field->fieldname}";
            $query->leftJoin("{$target->table_name} as {$alias}", "{$alias}.id", '=', "{$table}.{$field->fieldname}")
                ->addSelect("{$alias}.{$target->titleColumn()} as {$field->fieldname}__title");
        }

        return $query;
    }

    /** @param list<DocField> $listed */
    private static function columns(DocType $docType, array $listed): array
    {
        $table = $docType->table_name;
        $columns = [];

        if ($docType->hasNameColumn()) {
            $columns[] = self::text('name', __('ID'), $table, searchable: true, sortable: true)->weight('medium');
        }

        if ($docType->is_submittable) {
            $columns[] = TextColumn::make('docstatus')->label(__('Status'))->badge()
                ->formatStateUsing(fn (DocStatus $state) => $state->label())
                ->color(fn (DocStatus $state) => $state->color());
        }

        foreach ($listed as $field) {
            $qualified = "{$table}.{$field->fieldname}";
            $sortable = $field->is_indexed;
            $searchable = $field->in_search || $field->fieldname === $docType->title_field;

            $columns[] = match ($field->fieldtype) {
                FieldType::Check => IconColumn::make($field->fieldname)->label($field->displayLabel())->boolean()
                    ->sortable($sortable, fn (Builder $query, string $direction) => $query->orderBy($qualified, $direction)),
                FieldType::Link => self::translated(TextColumn::make("{$field->fieldname}__title")->label($field->displayLabel()), DocType::query()->where('name', $field->linkTarget())->first(), $field->fieldname),
                FieldType::Date => self::text($field->fieldname, $field->displayLabel(), $table, $searchable, $sortable)->date(),
                FieldType::Datetime => self::text($field->fieldname, $field->displayLabel(), $table, $searchable, $sortable)->dateTime(),
                FieldType::Select => self::text($field->fieldname, $field->displayLabel(), $table, $searchable, $sortable)
                    ->formatStateUsing(fn ($state) => filled($state) ? __((string) $state) : $state),
                FieldType::Int, FieldType::Float, FieldType::Currency => self::text($field->fieldname, $field->displayLabel(), $table, false, $sortable)
                    ->numeric(decimalPlaces: $field->fieldtype === FieldType::Int ? 0 : null)->alignEnd(),
                default => $field->is_translatable
                    ? self::translated(self::text($field->fieldname, $field->displayLabel(), $table, false, $sortable), $docType, null)
                        ->searchable($searchable, fn (Builder $query, string $search) => $query->where(fn ($q) => $q
                            ->where("{$table}.{$field->fieldname}", 'ilike', '%'.addcslashes($search, '%_\\').'%')
                            ->orWhereIn("{$table}.id", app(DataTranslations::class)->matching($docType, $search))))
                    : self::text($field->fieldname, $field->displayLabel(), $table, $searchable, $sortable),
            };
        }

        return $columns;
    }

    /**
     * Shows a translatable title in the user's language (spec §4.3): the
     * record's own ($idColumn null) or the linked record's (by its id column).
     */
    private static function translated(TextColumn $column, ?DocType $docType, ?string $idColumn): TextColumn
    {
        $field = $docType?->title_field ? $docType->field($docType->title_field) : null;
        if (! $field?->is_translatable) {
            return $column;
        }
        $name = $docType->name;
        $titleField = $field->fieldname;

        return $column->formatStateUsing(fn ($state, $record) => DataTranslations::map($name, $titleField)[(int) ($idColumn ? $record->{$idColumn} : $record->getKey())] ?? $state);
    }

    private static function text(string $column, string $label, string $table, bool $searchable, bool $sortable): TextColumn
    {
        return TextColumn::make($column)
            ->label($label)
            ->searchable($searchable, fn (Builder $query, string $search) => $query->where("{$table}.{$column}", 'ilike', '%'.addcslashes($search, '%_\\').'%'))
            ->sortable($sortable, fn (Builder $query, string $direction) => $query->orderBy("{$table}.{$column}", $direction));
    }

    private static function filters(DocType $docType): array
    {
        $table = $docType->table_name;
        $filters = [];

        if ($docType->is_submittable) {
            $filters[] = SelectFilter::make('docstatus')->label(__('Status'))
                ->options(collect(DocStatus::cases())->mapWithKeys(fn (DocStatus $s) => [$s->value => $s->label()])->all())
                ->query(fn (Builder $query, array $data) => $query->when(isset($data['value']) && $data['value'] !== '', fn ($q) => $q->where("{$table}.docstatus", (int) $data['value'])));
        }

        foreach ($docType->dataFields()->where('in_filter', true) as $field) {
            $name = $field->fieldname;
            $qualified = "{$table}.{$name}";
            $label = $field->displayLabel();

            $filters[] = match ($field->fieldtype) {
                FieldType::Select => SelectFilter::make($name)->label($label)
                    ->options($field->selectChoices())
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $v) => $q->where($qualified, $v))),
                FieldType::Check => TernaryFilter::make($name)->label($label)->queries(
                    true: fn (Builder $query) => $query->where($qualified, true),
                    false: fn (Builder $query) => $query->where(fn ($q) => $q->where($qualified, false)->orWhereNull($qualified)),
                ),
                FieldType::Link => Filter::make($name)
                    ->schema([Select::make('value')->label($label)->searchable()
                        ->options(fn () => app(LinkOptions::class)->search($field->linkTarget(), null))
                        ->getSearchResultsUsing(fn (?string $s) => app(LinkOptions::class)->search($field->linkTarget(), $s))
                        ->getOptionLabelUsing(fn ($v) => app(LinkOptions::class)->label($field->linkTarget(), $v))])
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $v) => $q->where($qualified, $v))),
                FieldType::Date, FieldType::Datetime => Filter::make($name)
                    ->schema([
                        DatePicker::make('from')->label(__(':field from', ['field' => $label])),
                        DatePicker::make('until')->label(__(':field until', ['field' => $label])),
                    ])
                    ->query(fn (Builder $q, array $data) => $q
                        ->when($data['from'] ?? null, fn ($q, $v) => $q->whereDate($qualified, '>=', $v))
                        ->when($data['until'] ?? null, fn ($q, $v) => $q->whereDate($qualified, '<=', $v))),
                default => Filter::make($name)
                    ->schema([TextInput::make('value')->label($label)])
                    ->query(fn (Builder $query, array $data) => $query->when(filled($data['value'] ?? null), fn ($q) => $q->where($qualified, $data['value']))),
            };
        }

        return $filters;
    }
}
