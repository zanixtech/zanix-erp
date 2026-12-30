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
 *  - custom fields are kept, each after the field it followed;
 *  - a form the customer arranged keeps their order; any other follows the order in code;
 *  - standard fields removed from code are archived, never dropped (spec §4.8).
 */
class MetadataSync
{
    public function __construct(private readonly DocTypeRegistry $registry) {}

    public function sync(): void
    {
        DB::transaction(function () {
            $definitions = $this->registry->all();

            foreach ($definitions as $definition) {
                $this->syncDocType($definition);
            }

            $this->checkTableFields($definitions);
            $this->checkFetchFrom($definitions);
        });
    }

    private function syncDocType(DocTypeDefinition $definition): void
    {
        if (! Schema::hasTable($definition->table)) {
            throw new RuntimeException("Doc type \"{$definition->name}\" needs table \"{$definition->table}\", which does not exist. Add a tenant migration that creates it.");
        }

        $this->checkLifecycleColumns($definition);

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
        $arranged = $existing->contains(fn (DocField $f) => ! $f->is_custom && in_array('position', $f->customized ?? [], true));
        if (! $arranged) {
            $order = $this->orderFromCode($inCode, $existing->keys()->all());
        }
        $docType->fields()->where('is_custom', false)->whereNotIn('fieldname', $inCode)->update(['is_archived' => true]);

        foreach ($order as $position => $fieldname) {
            $docType->fields()->where('fieldname', $fieldname)->where('position', '!=', $position + 1)->update(['position' => $position + 1]);
        }
    }

    /**
     * The order in code, with the company's own (and removed) fields each after the field they followed.
     *
     * @param  list<string>  $inCode
     * @param  list<string>  $current
     * @return list<string>
     */
    private function orderFromCode(array $inCode, array $current): array
    {
        $order = $inCode;
        $previous = null;
        foreach ($current as $fieldname) {
            if (! in_array($fieldname, $inCode, true)) {
                array_splice($order, $previous === null ? 0 : array_search($previous, $order, true) + 1, 0, [$fieldname]);
            }
            $previous = $fieldname;
        }

        return $order;
    }

    private function checkLifecycleColumns(DocTypeDefinition $definition): void
    {
        $attributes = $definition->toAttributes();
        $required = [];

        if ($attributes['is_child']) {
            $required = ['parent_type', 'parent_id', 'parent_field', 'idx'];
            if (! $this->hasIndexOn($definition->table, 'parent_id') && ! $this->hasIndexOn($definition->table, 'parent_type')) {
                throw new RuntimeException("Child doc type \"{$definition->name}\" needs an index on (parent_type, parent_id) in \"{$definition->table}\".");
            }
        }

        if ($attributes['is_submittable']) {
            if ($attributes['naming_rule'] === NamingRule::None) {
                throw new RuntimeException("Submittable doc type \"{$definition->name}\" needs a document number: use NamingRule::Series or ManualOrSeries.");
            }
            $required = [...$required, 'name', 'docstatus', 'amended_from'];
        }

        foreach ($required as $column) {
            if (! Schema::hasColumn($definition->table, $column)) {
                throw new RuntimeException("Doc type \"{$definition->name}\" needs column \"{$column}\" in table \"{$definition->table}\". Add it in a tenant migration.");
            }
        }

        if ($attributes['controller'] && ! is_subclass_of($attributes['controller'], DocumentController::class)) {
            throw new RuntimeException("Controller of doc type \"{$definition->name}\" must extend ".DocumentController::class.'.');
        }
    }

    /** @param array<string, DocTypeDefinition> $definitions */
    private function checkTableFields(array $definitions): void
    {
        foreach ($definitions as $definition) {
            foreach ($definition->getFields() as $field) {
                if ($field->type !== FieldType::Table) {
                    continue;
                }

                $child = $definitions[$field->toAttributes()['options']] ?? null;
                if (! $child || ! $child->isChild()) {
                    throw new RuntimeException("Table field \"{$definition->name}.{$field->fieldname}\" must point at a child doc type (DocTypeDefinition::child()).");
                }
            }
        }
    }

    /** "customer_id.territory_id": a link field of the same doc type, and a column of the doc type it points at. */
    private function checkFetchFrom(array $definitions): void
    {
        foreach ($definitions as $definition) {
            $fields = collect($definition->getFields())->keyBy('fieldname');
            foreach ($fields as $field) {
                $fetchFrom = $field->toAttributes()['fetch_from'];
                if ($fetchFrom === null) {
                    continue;
                }

                [$linkName, $column] = array_pad(explode('.', $fetchFrom, 2), 2, '');
                $link = $fields->get($linkName);
                $target = $link && $link->type === FieldType::Link ? ($definitions[$link->toAttributes()['options']] ?? null) : null;
                if (! $target || $column === '' || ! Schema::hasColumn($target->table, $column)) {
                    throw new RuntimeException("Field \"{$definition->name}.{$field->fieldname}\" fetches from \"{$fetchFrom}\": that must be a link field of \"{$definition->name}\" and a column of the doc type it links to.");
                }
            }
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
