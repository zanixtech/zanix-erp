<?php

namespace App\Metadata;

use App\Models\DocField;
use App\Models\DocType;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Adds and changes fields at runtime, without code (spec §4.2).
 *
 * A custom field is a real column ("custom_<name>", ERPNext v15 naming) on the
 * doc type's table, so it can be indexed, filtered and sorted at 500K+ rows.
 * Removing a custom field archives it: the column and its data stay, and it
 * can be restored.
 */
class CustomFieldManager
{
    /**
     * @param  array{label: string, fieldtype: string|FieldType, options?: ?string, is_required?: bool, is_indexed?: bool,
     *               in_list_view?: bool, in_filter?: bool, default_value?: ?string, description?: ?string, insert_after?: ?string}  $input
     */
    public function add(DocType $docType, array $input): DocField
    {
        if (! $docType->allow_custom_fields) {
            throw ValidationException::withMessages([
                'label' => __(':doctype does not allow custom fields.', ['doctype' => $docType->displayLabel()]),
            ]);
        }

        $data = Validator::make($input, [
            'label' => ['required', 'string', 'max:140'],
            'fieldtype' => ['required', Rule::enum(FieldType::class)->except([FieldType::Table])],
            'options' => ['nullable', 'string', 'max:5000'],
            'description' => ['nullable', 'string', 'max:500'],
            'default_value' => ['nullable', 'string', 'max:500'],
            'insert_after' => ['nullable', 'string', Rule::exists('doc_fields', 'fieldname')->where('doc_type_id', $docType->id)],
            'is_required' => ['boolean'],
            'is_indexed' => ['boolean'],
            'in_list_view' => ['boolean'],
            'in_filter' => ['boolean'],
        ], [
            'insert_after.exists' => __('There is no field ":input" on this form to place the new field after. Choose a field from the list.'),
        ])->validate();

        $type = $data['fieldtype'] instanceof FieldType ? $data['fieldtype'] : FieldType::from($data['fieldtype']);
        $fieldname = $this->fieldnameFor($docType, $data['label'], $type);
        $this->validateOptions($type, $data['options'] ?? null);

        $indexed = $type->isIndexable() && (($data['is_indexed'] ?? false) || ($data['in_filter'] ?? false) || $type === FieldType::Link);

        return DB::transaction(function () use ($docType, $data, $type, $fieldname, $indexed) {
            if ($type->hasColumn()) {
                Schema::table($docType->table_name, function (Blueprint $table) use ($type, $fieldname, $indexed) {
                    $type->addColumn($table, $fieldname);

                    if ($indexed) {
                        $table->index($fieldname);
                    }
                });
            }

            $position = $this->positionAfter($docType, $data['insert_after'] ?? null);
            $docType->fields()->where('position', '>=', $position)->increment('position');

            return $docType->fields()->create([
                'fieldname' => $fieldname,
                'fieldtype' => $type,
                'label' => ['en' => $data['label']],
                'description' => filled($data['description'] ?? null) ? ['en' => $data['description']] : null,
                'options' => $type === FieldType::Link ? trim($data['options']) : ($data['options'] ?? null),
                'default_value' => $data['default_value'] ?? null,
                'is_custom' => true,
                'is_required' => $type->hasColumn() && ($data['is_required'] ?? false),
                'is_indexed' => $indexed,
                'in_list_view' => $data['in_list_view'] ?? false,
                'in_filter' => $type->hasColumn() && ($data['in_filter'] ?? false),
                'position' => $position,
            ]);
        });
    }

    /**
     * Changes properties of a field. On a standard field only the customisable
     * properties change, and they are remembered so updates don't undo them.
     *
     * @param  array<string, mixed>  $changes
     */
    public function update(DocField $field, array $changes): DocField
    {
        if (isset($changes['label']) && is_string($changes['label'])) {
            $changes['label'] = array_merge($field->label ?? [], ['en' => $changes['label']]);
        }
        if (array_key_exists('description', $changes) && ! is_array($changes['description'])) {
            $changes['description'] = filled($changes['description']) ? array_merge($field->description ?? [], ['en' => $changes['description']]) : null;
        }

        // Only real changes count, so a standard field keeps following code for everything else.
        $changes = array_filter($changes, fn ($value, $key) => $field->{$key} != $value, ARRAY_FILTER_USE_BOTH);

        $allowed = $field->is_custom
            ? [...DocField::CUSTOMIZABLE, 'options', 'is_indexed']
            : DocField::CUSTOMIZABLE;

        if ($blocked = array_diff(array_keys($changes), $allowed)) {
            throw ValidationException::withMessages([
                reset($blocked) => __('":property" cannot be changed on the standard field ":field". You can change: :allowed.', [
                    'property' => reset($blocked),
                    'field' => $field->displayLabel(),
                    'allowed' => implode(', ', $allowed),
                ]),
            ]);
        }

        $required = $changes['is_required'] ?? $field->is_required;
        $hidden = $changes['is_hidden'] ?? $field->is_hidden;

        if ($required && $hidden) {
            throw ValidationException::withMessages([
                'is_hidden' => __(':field is required, so it cannot be hidden. Make it optional first, or keep it visible.', ['field' => $field->displayLabel()]),
            ]);
        }

        if (! $field->is_custom && ($changes['is_required'] ?? null) === false && $field->is_required && ! in_array('is_required', $field->customized ?? [], true)) {
            throw ValidationException::withMessages([
                'is_required' => __(':field is required by Zanix, so it cannot be made optional.', ['field' => $field->displayLabel()]),
            ]);
        }

        if (array_key_exists('options', $changes)) {
            $this->validateOptions($field->fieldtype, $changes['options']);
        }

        return DB::transaction(function () use ($field, $changes) {
            if ($field->is_custom && array_key_exists('is_indexed', $changes) && $field->fieldtype->isIndexable() && $changes['is_indexed'] !== $field->is_indexed) {
                $table = $field->docType->table_name;
                Schema::table($table, fn (Blueprint $t) => $changes['is_indexed'] ? $t->index($field->fieldname) : $t->dropIndex([$field->fieldname]));
            }

            if (! $field->is_custom) {
                $changes['customized'] = array_values(array_unique([...($field->customized ?? []), ...array_keys($changes)]));
            }

            $field->fill($changes)->save();

            return $field;
        });
    }

    /**
     * What "Edit field" in Customize form sends (spec §4.2): layout fields only
     * take a label, standard fields keep their choices and index, and a custom
     * field used as a filter gets an index.
     *
     * @param  array<string, mixed>  $data
     */
    public function edit(DocField $field, array $data): DocField
    {
        if (! $field->fieldtype->hasColumn()) {
            $data = ['label' => $data['label'] ?? null];
        }
        if (! $field->is_custom) {
            unset($data['options'], $data['is_indexed']);
        }
        if ($field->is_custom && ($data['in_filter'] ?? false) && $field->fieldtype->isIndexable()) {
            $data['is_indexed'] = true;
        }
        if (! filled($data['label'] ?? null)) {
            throw ValidationException::withMessages(['label' => __('Enter a label.')]);
        }
        $data = array_intersect_key($data, array_flip([...DocField::CUSTOMIZABLE, 'options', 'is_indexed']));
        $keepDefault = $field->fieldtype->hasColumn() ? ['default_value' => $data['default_value'] ?? null] : [];

        return $this->update($field, array_filter($data, fn ($v) => $v !== null) + $keepDefault);
    }

    /** Removes a custom field from forms and lists. Its column and data are kept. */
    public function archive(DocField $field): void
    {
        if (! $field->is_custom) {
            throw ValidationException::withMessages([
                'fieldname' => __(':field is a standard field and cannot be removed. You can hide it instead, if it is optional.', ['field' => $field->displayLabel()]),
            ]);
        }

        $field->update(['is_archived' => true]);
    }

    public function restore(DocField $field): void
    {
        $field->update(['is_archived' => false]);
    }

    /**
     * Saves a new field order. Standard fields that moved remember it.
     *
     * @param  list<string>  $fieldnames
     */
    public function reorder(DocType $docType, array $fieldnames): void
    {
        DB::transaction(function () use ($docType, $fieldnames) {
            $fields = $docType->fields()->get()->keyBy('fieldname');

            foreach (array_values($fieldnames) as $i => $fieldname) {
                $field = $fields->get($fieldname);
                if (! $field || $field->position === $i + 1) {
                    continue;
                }
                $field->position = $i + 1;
                if (! $field->is_custom) {
                    $field->customized = array_values(array_unique([...($field->customized ?? []), 'position']));
                }
                $field->save();
            }
        });
    }

    private function fieldnameFor(DocType $docType, string $label, FieldType $type): string
    {
        $base = 'custom_'.Str::limit(Str::snake(Str::ascii($label)), 50, '');
        $base = preg_replace('/[^a-z0-9_]/', '', $base);

        if ($base === 'custom_') {
            $base = 'custom_'.$type->value;
        }

        $name = $base;
        for ($i = 2; $docType->fields()->where('fieldname', $name)->exists() || ($type->hasColumn() && Schema::hasColumn($docType->table_name, $name)); $i++) {
            $name = "{$base}_{$i}";
        }

        return $name;
    }

    private function validateOptions(FieldType $type, ?string $options): void
    {
        if ($type === FieldType::Select && count(array_filter(array_map('trim', explode("\n", (string) $options)), 'strlen')) < 1) {
            throw ValidationException::withMessages([
                'options' => __('A choice list needs at least one option. Enter one option per line, for example "Cash" and "Card".'),
            ]);
        }

        if ($type === FieldType::Link && ! DocType::query()->where('name', trim((string) $options))->where('is_child', false)->exists()) {
            throw ValidationException::withMessages([
                'options' => __('Choose which kind of record this field links to (for example Company).'),
            ]);
        }
    }

    private function positionAfter(DocType $docType, ?string $insertAfter): int
    {
        if ($insertAfter) {
            return (int) $docType->fields()->where('fieldname', $insertAfter)->value('position') + 1;
        }

        return (int) $docType->fields()->max('position') + 1;
    }
}
