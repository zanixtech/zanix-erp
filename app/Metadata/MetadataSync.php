<?php

namespace App\Metadata;

use App\Models\DocField;
use App\Models\DocType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Writes the code-defined doc types into the current tenant's metadata
 * tables. Safe to run on every deploy:
 *  - new standard fields are added after the field they follow in code;
 *  - properties the customer changed on a standard field are kept;
 *  - custom fields and the customer's field order are kept;
 *  - standard fields removed from code are archived, never dropped (spec §4.8).
 */
class MetadataSync
{
    public function __construct(private readonly DocTypeRegistry $registry) {}

    public function sync(): void
    {
        DB::transaction(function () {
            foreach ($this->registry->all() as $definition) {
                $this->syncDocType($definition);
            }
        });
    }

    private function syncDocType(DocTypeDefinition $definition): void
    {
        if (! Schema::hasTable($definition->table)) {
            throw new RuntimeException("Doc type \"{$definition->name}\" needs table \"{$definition->table}\", which does not exist. Add a tenant migration that creates it.");
        }

        $docType = DocType::query()->updateOrCreate(['name' => $definition->name], $this->mergeLabel(
            DocType::query()->where('name', $definition->name)->first(),
            $definition->toAttributes(),
        ));

        $existing = $docType->fields()->get()->keyBy('fieldname');
        $order = $existing->keys()->all(); // current order (customer's order wins)
        $previous = null;

        foreach ($definition->getFields() as $field) {
            $attributes = $field->toAttributes();

            if ($field->type->hasColumn() && ! Schema::hasColumn($definition->table, $field->fieldname)) {
                throw new RuntimeException("Field \"{$definition->name}.{$field->fieldname}\" has no column in table \"{$definition->table}\". Add it in a tenant migration.");
            }

            if ($attributes['is_indexed'] && ! $this->hasIndexOn($definition->table, $field->fieldname)) {
                throw new RuntimeException("Field \"{$definition->name}.{$field->fieldname}\" is filtered, searched, linked or unique, so it must be indexed (spec §3). Add an index on \"{$definition->table}.{$field->fieldname}\" in a tenant migration.");
            }

            /** @var DocField|null $current */
            $current = $existing->get($field->fieldname);

            if ($current) {
                $current->fill($this->withoutCustomized($current, $attributes) + ['is_archived' => false])->save();
            } else {
                $docType->fields()->create($attributes + ['is_custom' => false, 'position' => 0]);
                $index = $previous === null ? 0 : array_search($previous, $order, true) + 1;
                array_splice($order, $index, 0, [$field->fieldname]);
            }

            $previous = $field->fieldname;
        }

        $inCode = array_map(fn (FieldDefinition $f) => $f->fieldname, $definition->getFields());
        $docType->fields()->where('is_custom', false)->whereNotIn('fieldname', $inCode)->update(['is_archived' => true]);

        foreach ($order as $position => $fieldname) {
            $docType->fields()->where('fieldname', $fieldname)->where('position', '!=', $position + 1)->update(['position' => $position + 1]);
        }
    }

    /** True if an index starts with this column (usable for filtering and sorting). */
    private function hasIndexOn(string $table, string $column): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn (array $index) => ($index['columns'][0] ?? null) === $column);
    }

    /** Keeps translations humans added; only the English text comes from code. */
    private function mergeLabel(?DocType $current, array $attributes): array
    {
        if ($current) {
            $attributes['label'] = array_merge($current->label ?? [], $attributes['label']);
        }

        return $attributes;
    }

    private function withoutCustomized(DocField $current, array $attributes): array
    {
        foreach (['label', 'description'] as $translatable) {
            if ($attributes[$translatable] !== null) {
                $attributes[$translatable] = array_merge($current->{$translatable} ?? [], $attributes[$translatable]);
            }
        }

        return array_diff_key($attributes, array_flip($current->customized ?? []));
    }
}
