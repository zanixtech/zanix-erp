<?php

namespace App\Metadata;

use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use DateTimeInterface;

/** Search and labels for Link fields, always bounded (spec §3: no unbounded lists). */
class LinkOptions
{
    public const LIMIT = 50;

    /**
     * @param  array<string, mixed>  $filters  column => value the records must have (link filters)
     * @param  list<int|string>  $except  ids not to offer
     * @return array<int, string> id => title
     */
    public function search(string $target, ?string $search, array $filters = [], array $except = []): array
    {
        $docType = DocType::named($target);
        $query = Document::for($docType)->newQuery();
        $title = $docType->titleColumn();
        $columns = array_unique(array_filter([$title, $docType->hasNameColumn() ? 'name' : null, $docType->subtitle_field]));

        if ($docType->enabled_field) {
            $query->where($docType->enabled_field, true);
        }

        // Users restricted to some branches (companies, warehouses ...) only get those.
        if (($user = auth()->user()) instanceof User && ($allowed = app(Permissions::class)->allowedIds($user, $docType)) !== null) {
            $query->whereKey($allowed);
        }

        foreach ($filters as $column => $value) {
            $query->where($column, $value);
        }

        if ($except) {
            $query->whereKeyNot($except);
        }

        if (filled($search)) {
            $like = addcslashes($search, '%_\\');
            $translated = app(DataTranslations::class)->matching($docType, $search);
            $query->where(function ($q) use ($columns, $like, $translated, $docType) {
                foreach ($columns as $column) {
                    $q->orWhere($column, 'ilike', '%'.$like.'%');
                }
                // The name in another language (spec §4.3) finds it too.
                $translated && $q->orWhereIn($q->getModel()->getKeyName(), $translated);
                // So do searchable fields of its rows, e.g. an item's barcodes (spec §6.2).
                foreach ($docType->tableFields() as $table) {
                    $child = $docType->childDocType($table);
                    foreach ($child->dataFields()->where('in_search', true) as $field) {
                        $q->orWhereIn($q->getModel()->getKeyName(), fn ($sub) => $sub->select('parent_id')->from($child->table_name)
                            ->where(['parent_type' => $docType->name, 'parent_field' => $table->fieldname])->where($field->fieldname, 'ilike', $like));
                    }
                }
            });
            // What starts with the search comes first ("Rent" before "Current Assets").
            $query->orderByRaw('case when '.implode(' or ', array_map(fn ($c) => "{$c}::text ilike ?", $columns)).' then 0 else 1 end', array_fill(0, count($columns), $like.'%'));
        }

        return $query->orderBy($title)->limit(self::LIMIT)->get(array_values(array_unique([$query->getModel()->getKeyName(), ...$columns])))
            ->mapWithKeys(fn (Document $d) => [$d->getKey() => $this->labelFor($docType, $d)])->all();
    }

    /**
     * Whether these choices are all there are, and their labels hold everything a search looks in: the
     * screen then searches them by itself. Not so for names in other languages or rows (an item's barcodes).
     *
     * @param  array<int, string>  $options  what search() gave without a search
     */
    public function isWhole(string $target, array $options): bool
    {
        $docType = DocType::named($target);

        return count($options) < self::LIMIT
            && ! $docType->field((string) $docType->title_field)?->is_translatable
            && ! $docType->tableFields()->contains(fn ($table) => $docType->childDocType($table)->dataFields()->contains('in_search', true));
    }

    public function label(string $target, mixed $id): ?string
    {
        if (blank($id)) {
            return null;
        }

        $docType = DocType::named($target);
        $document = Document::for($docType)->newQuery()->find($id);

        return $document ? $this->labelFor($docType, $document) : null;
    }

    private function labelFor(DocType $docType, Document $document): string
    {
        $title = $docType->title_field && $docType->field($docType->title_field)?->is_translatable
            ? (DataTranslations::map($docType->name, $docType->title_field)[(int) $document->getKey()] ?? $document->title())
            : $document->title();

        if ($docType->subtitle_field && filled($subtitle = $document->getAttribute($docType->subtitle_field))) {
            $title .= ' · '.($subtitle instanceof DateTimeInterface ? $subtitle->format('Y-m-d') : $subtitle);
        }

        return $docType->hasNameColumn() && $docType->title_field && $document->name !== $title
            ? "{$document->name}: {$title}"
            : $title;
    }
}
