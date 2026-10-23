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

    /** @return array<int, string> id => title */
    public function search(string $target, ?string $search): array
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

        if (filled($search)) {
            $query->where(function ($q) use ($columns, $search) {
                foreach ($columns as $column) {
                    $q->orWhere($column, 'ilike', '%'.addcslashes($search, '%_\\').'%');
                }
            });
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
