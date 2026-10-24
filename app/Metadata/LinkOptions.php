<?php

namespace App\Metadata;

use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;

/** Search and labels for Link fields, always bounded (spec §3: no unbounded lists). */
class LinkOptions
{
    public const LIMIT = 50;

    /**
     * @param  array<string, mixed>  $filters  column => value the records must have (link filters)
     * @return array<int, string> id => title
     */
    public function search(string $target, ?string $search, array $filters = []): array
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

        if (filled($search)) {
            $like = addcslashes($search, '%_\\');
            $query->where(function ($q) use ($columns, $like) {
                foreach ($columns as $column) {
                    $q->orWhere($column, 'ilike', '%'.$like.'%');
                }
            });
            // What starts with the search comes first ("Rent" before "Current Assets").
            $query->orderByRaw('case when '.implode(' or ', array_map(fn ($c) => "{$c}::text ilike ?", $columns)).' then 0 else 1 end', array_fill(0, count($columns), $like.'%'));
        }

        return $query->orderBy($title)->limit(self::LIMIT)->get()
            ->mapWithKeys(fn (Document $d) => [$d->getKey() => $this->labelFor($docType, $d)])->all();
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
        $title = $document->title();

        if ($docType->subtitle_field && filled($subtitle = $document->getAttribute($docType->subtitle_field))) {
            $title .= " · {$subtitle}";
        }

        return $docType->hasNameColumn() && $docType->title_field && $document->name !== $title
            ? "{$document->name}: {$title}"
            : $title;
    }
}
