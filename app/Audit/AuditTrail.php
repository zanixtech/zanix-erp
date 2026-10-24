<?php

namespace App\Audit;

use App\Metadata\FieldType;
use App\Models\DocField;
use App\Models\DocType;
use App\Models\Document;
use App\Models\DocumentActivity;
use App\Models\User;
use App\Webhooks\WebhookDispatcher;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Writes and reads documents' activity logs (spec §4.5). Changes are stored
 * with readable values (link titles, Yes/No, dates) as they were at that
 * moment, so the log still reads correctly after linked records change.
 */
class AuditTrail
{
    /** @param array<string, mixed> $details */
    public function record(Document $document, Activity $action, ?User $user = null, array $details = []): DocumentActivity
    {
        $activity = DocumentActivity::query()->create([
            'doc_type_id' => $document->docType()->id,
            'document_id' => $document->getKey(),
            'action' => $action->value,
            'user_id' => $user?->id,
            'details' => $details ?: null,
        ]);

        // Other systems hear about changes through webhooks (spec §4.13).
        app(WebhookDispatcher::class)->dispatch($document, $activity);

        return $activity;
    }

    /**
     * Field-by-field differences between two states of a document, including
     * its lines (rows added, removed or changed).
     *
     * @param  array<string, mixed>  $before  parent attributes plus rows under each table field
     * @param  array<string, mixed>  $after
     * @return array{fields?: list<array{field: string, label: string, old: ?string, new: ?string}>, rows?: array<string, mixed>}
     */
    public function diff(DocType $docType, array $before, array $after): array
    {
        $changes = [];

        if ($fields = $this->fieldChanges($docType, $before, $after)) {
            $changes['fields'] = $fields;
        }

        foreach ($docType->tableFields() as $table) {
            $rows = $this->rowChanges($docType->childDocType($table), $before[$table->fieldname] ?? [], $after[$table->fieldname] ?? []);
            if ($rows) {
                $changes['rows'][$table->fieldname] = ['label' => $table->displayLabel()] + $rows;
            }
        }

        return $changes;
    }

    /** @return Collection<int, DocumentActivity> newest first */
    public function for(Document $document, int $limit = 50): Collection
    {
        return DocumentActivity::query()->with('user')
            ->where(['doc_type_id' => $document->docType()->id, 'document_id' => $document->getKey()])
            ->orderByDesc('id')->limit($limit)->get();
    }

    /** @return list<array{field: string, label: string, old: ?string, new: ?string}> */
    private function fieldChanges(DocType $docType, array $before, array $after): array
    {
        $changes = [];

        foreach ($docType->dataFields() as $field) {
            $old = $this->display($field, $before[$field->fieldname] ?? null);
            $new = $this->display($field, $after[$field->fieldname] ?? null);

            if ($old !== $new) {
                $changes[] = ['field' => $field->fieldname, 'label' => $field->displayLabel(), 'old' => $old, 'new' => $new];
            }
        }

        return $changes;
    }

    /** @return array{added?: list<string>, removed?: list<string>, changed?: list<array>} */
    private function rowChanges(DocType $childType, array $before, array $after): array
    {
        $byId = fn (array $rows) => collect($rows)->filter(fn ($r) => isset($r['id']))->keyBy('id');
        $old = $byId($before);
        $new = $byId($after);
        $result = [];

        foreach ($new as $id => $row) {
            if (! $old->has($id)) {
                $result['added'][] = $this->rowTitle($childType, $row);
            } elseif ($fields = $this->fieldChanges($childType, $old->get($id), $row)) {
                $result['changed'][] = ['row' => (int) ($row['idx'] ?? 0), 'title' => $this->rowTitle($childType, $row), 'fields' => $fields];
            }
        }

        foreach ($old as $id => $row) {
            if (! $new->has($id)) {
                $result['removed'][] = $this->rowTitle($childType, $row);
            }
        }

        return $result;
    }

    /** A row's first filled field, e.g. the item name, to name it in the log. */
    private function rowTitle(DocType $childType, array $row): string
    {
        foreach ($childType->dataFields() as $field) {
            if (filled($value = $this->display($field, $row[$field->fieldname] ?? null))) {
                return $value;
            }
        }

        return __('Row :n', ['n' => $row['idx'] ?? '?']);
    }

    /** The value as people read it: link titles, Yes/No, plain dates and numbers. */
    private function display(DocField $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match ($field->fieldtype) {
            FieldType::Check => $value ? __('Yes') : __('No'),
            FieldType::Link => $this->linkTitle($field, $value),
            FieldType::Date => $value instanceof CarbonInterface ? $value->toDateString() : substr((string) $value, 0, 10),
            FieldType::Datetime => $value instanceof CarbonInterface ? $value->format('Y-m-d H:i') : (string) $value,
            FieldType::Currency, FieldType::Float => $this->number((string) $value),
            default => (string) (is_scalar($value) ? $value : json_encode($value)),
        };
    }

    private function linkTitle(DocField $field, mixed $id): string
    {
        $target = DocType::query()->where('name', $field->linkTarget())->first();
        $record = $target ? Document::for($target)->newQuery()->find($id) : null;

        return $record ? $record->title() : (string) $id;
    }

    /** 1500.000 → 1500, 12.500 → 12.5 (the stored value is exact; this is for reading). */
    private function number(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
