<?php

namespace App\Metadata;

use App\Models\DocField;
use App\Models\DocType;
use App\Models\User;

/**
 * What saving would work out for the values on a form, without saving: line
 * amounts, totals, outstanding ... (the read-only fields), the fields saving
 * fills when left empty (the controller's formFills() and rowFills()), and the
 * names of the links among them. The web form and the API's calculate share it.
 */
final class FormCalculation
{
    public function __construct(private readonly DocumentService $documents, private readonly LinkOptions $links) {}

    /**
     * @param  array<string, mixed>  $input  the form's values, as the API takes them
     * @param  bool  $forScreen  also what the doc type's own form design shows (DocumentController::screenInfo), as "info"
     * @return array{values: array<string, mixed>, fills: array<string, mixed>, rowFills: array<string, list<string>>, labels: array<string, array<string, string>>, hints: array<string, array<int, array<string, string>>>}
     */
    public function for(DocType $docType, array $input, ?User $user, bool $forScreen = false): array
    {
        $data = $this->documents->preview($docType, $input, $user);
        $label = fn (DocField $field, mixed $id) => $this->links->label((string) $field->linkTarget(), $id);

        $values = [];
        $labels = [];
        $hidden = $user ? $docType->controllerInstance()->hiddenFor($user) : [];
        foreach ($docType->dataFields() as $field) {
            if (in_array($field->fieldname, $hidden, true)) {
                continue;
            }
            if ($field->is_read_only && array_key_exists($field->fieldname, $data) && $field->fieldtype !== FieldType::Table) {
                $values[$field->fieldname] = $data[$field->fieldname];
                if ($field->fieldtype === FieldType::Link && filled($data[$field->fieldname])) {
                    $labels[$field->fieldname] = [(string) $data[$field->fieldname] => $label($field, $data[$field->fieldname])];
                }
            }
        }
        // Fields saving fills when left empty (sent empty by the form when it filled them itself).
        $fills = [];
        foreach ($docType->controllerInstance()->formFills() as $name) {
            $field = $docType->field($name);
            $fills[$name] = $data[$name] ?? null;
            if ($field?->fieldtype === FieldType::Link && filled($fills[$name])) {
                $labels[$name] = [(string) $fills[$name] => $label($field, $fills[$name])];
            }
        }
        $rowFills = [];
        $rowFillNames = $docType->controllerInstance()->rowFills();
        foreach ($docType->tableFields() as $table) {
            $child = $docType->childDocType($table);
            // With "is free": a free line the rules add may move, so the form pairs free and paid lines apart.
            $readOnly = $child->dataFields()->filter(fn (DocField $f) => $f->is_read_only || $f->fieldname === 'is_free_item')->pluck('fieldname');
            $fillNames = $rowFillNames[$table->fieldname] ?? [];
            $rows = collect($data[$table->fieldname] ?? [])->values()->map(fn ($row) => (array) $row);
            $values[$table->fieldname] = $rows->map(fn (array $row) => collect($row)->only($readOnly->merge($fillNames))->all())->all();
            if ($fillNames) {
                $rowFills[$table->fieldname] = $fillNames;
            }
            // Names for the links the rows show (a unit, a warehouse ...), or the form would show their numbers.
            foreach ($child->dataFields() as $field) {
                if ($field->fieldtype !== FieldType::Link || (! $field->is_read_only && ! in_array($field->fieldname, $fillNames, true))) {
                    continue;
                }
                foreach ($rows->pluck($field->fieldname)->filter(fn ($v) => filled($v))->unique() as $id) {
                    $labels[$table->fieldname.'.'.$field->fieldname][(string) $id] = $label($field, $id);
                }
            }
        }

        return ['values' => $values, 'fills' => $fills, 'rowFills' => $rowFills, 'labels' => $labels, 'hints' => $docType->controllerInstance()->rowHints($data)]
            + ($forScreen && $user && $docType->controllerInstance()->screen() ? ['info' => $docType->controllerInstance()->screenInfo($data, $user)] : []);
    }
}
