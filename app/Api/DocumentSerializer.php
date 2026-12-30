<?php

namespace App\Api;

use App\Metadata\DocStatus;
use App\Metadata\DocumentService;
use App\Metadata\FieldType;
use App\Models\DocField;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use Carbon\CarbonInterface;

/**
 * A document as the API returns it: stored values (amounts as exact decimal
 * strings, dates as YYYY-MM-DD, links as ids), its lines, status and times.
 */
class DocumentSerializer
{
    public function __construct(private readonly DocumentService $documents) {}

    /** @return array<string, mixed> */
    public function document(Document $document, bool $withRows = true): array
    {
        $docType = $document->docType();
        $data = ['id' => $document->getKey()];

        if ($docType->hasNameColumn()) {
            $data['name'] = $document->getAttribute('name');
        }

        // Values kept elsewhere (a bundle's price) are read for one document, not for each of a list.
        $live = $withRows ? $docType->controllerInstance()->liveValues($document) : [];
        if ($live && ($user = auth()->user()) instanceof User) {
            $live = array_merge($live, array_fill_keys($docType->controllerInstance()->hiddenFor($user), null));
        }
        foreach ($docType->dataFields() as $field) {
            $data[$field->fieldname] = $this->value($field, array_key_exists($field->fieldname, $live) ? $live[$field->fieldname] : $document->getAttribute($field->fieldname));
        }

        if ($withRows) {
            foreach ($docType->tableFields() as $table) {
                $child = $docType->childDocType($table);
                $data[$table->fieldname] = $this->documents->rows($document, $table->fieldname)->map(function (Document $row) use ($child) {
                    $values = ['id' => $row->getKey(), 'idx' => $row->getAttribute('idx')];
                    foreach ($child->dataFields() as $field) {
                        $values[$field->fieldname] = $this->value($field, $row->getAttribute($field->fieldname));
                    }

                    return $values;
                })->all();
            }
        }

        if ($docType->is_submittable && $document->docstatus instanceof DocStatus) {
            $data['docstatus'] = $document->docstatus->value;
            // A document type with its own status ("Unpaid", "To Deliver and Bill") keeps it; docstatus says draft, submitted or cancelled.
            if (! array_key_exists('status', $data)) {
                $data['status'] = strtolower($document->docstatus->name);
            }
            $data['amended_from'] = $document->getAttribute('amended_from');
        }

        $data['created_at'] = $document->created_at?->toIso8601String();
        $data['updated_at'] = $document->updated_at?->toIso8601String();

        return $data;
    }

    /** @return array<string, mixed> the doc type's fields, for clients and the OpenAPI description */
    public function docType(DocType $docType): array
    {
        $field = fn (DocField $f) => array_filter([
            'fieldname' => $f->fieldname,
            'type' => $f->fieldtype->value,
            'label' => $f->displayLabel(),
            'required' => $f->is_required,
            'read_only' => $f->is_read_only,
            'unique' => $f->is_unique,
            'options' => $f->fieldtype === FieldType::Select ? $f->selectOptions() : null,
            'link' => $f->linkTarget(),
            'custom' => $f->is_custom,
            'filterable' => $f->in_filter || $f->is_indexed,
        ], fn ($v) => $v !== null && $v !== false);

        return [
            'name' => $docType->name,
            'label' => $docType->displayLabel(),
            'submittable' => $docType->is_submittable,
            'naming' => $docType->naming_rule->value,
            'fields' => $docType->dataFields()->map($field)->values()->all(),
            'tables' => $docType->tableFields()->map(fn (DocField $t) => [
                'fieldname' => $t->fieldname,
                'label' => $t->displayLabel(),
                'doctype' => $t->options,
                'fields' => $docType->childDocType($t)->dataFields()->map($field)->values()->all(),
            ])->values()->all(),
        ];
    }

    private function value(DocField $field, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($field->fieldtype) {
            FieldType::Date => $value instanceof CarbonInterface ? $value->toDateString() : substr((string) $value, 0, 10),
            FieldType::Datetime => $value instanceof CarbonInterface ? $value->toIso8601String() : (string) $value,
            FieldType::Currency, FieldType::Float => (string) $value,
            FieldType::Int, FieldType::Link => (int) $value,
            FieldType::Check => (bool) $value,
            default => $value,
        };
    }
}
