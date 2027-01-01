<?php

namespace App\Documents;

use App\Metadata\FieldType;
use App\Metadata\FormAction;
use App\Metadata\NamingRule;
use App\Models\DocField;
use App\Models\DocType;

/**
 * The form of any doc type from its metadata (spec §4.2), described as data
 * for the React screens: tab, section and column breaks become the layout,
 * data fields become inputs, table fields become child tables. Required
 * fields always show; optional ones can be hidden for everyone or by the
 * user ("My form"); read-only fields are shown, never sent back.
 * Validation stays in DocumentService.
 */
final class FormLayout
{
    /**
     * @param  'create'|'edit'  $operation
     * @param  list<string>  $hiddenForUser
     * @param  list<string>  $namingPatterns  numbering patterns the user can choose from (create only)
     * @return list<array{label: ?string, sections: list<array{label: ?string, columns: list<list<array<string, mixed>>>}>}>
     */
    public static function for(DocType $docType, string $operation, array $hiddenForUser = [], array $namingPatterns = []): array
    {
        $tabs = [['label' => null, 'sections' => [['label' => null, 'columns' => [[]]]]]];
        $controller = $docType->controllerInstance();
        $listed = $controller->optionFields(); // fields whose choices the doc type lists itself
        $tableActions = $controller->tableActions();
        $choices = $controller->formChoices();
        $inline = $controller->inlineTables();

        foreach ($docType->fields as $field) {
            if ($field->is_archived) {
                continue;
            }
            $t = array_key_last($tabs);
            $s = array_key_last($tabs[$t]['sections']);
            $c = array_key_last($tabs[$t]['sections'][$s]['columns']);

            match ($field->fieldtype) {
                FieldType::TabBreak => $tabs[] = ['label' => $field->displayLabel(), 'sections' => [['label' => null, 'columns' => [[]]]]],
                // A section with a blank label has no heading: it carries on the one before (e.g. the invoice's payment under its details).
                FieldType::SectionBreak => $tabs[$t]['sections'][] = ['label' => collect((array) $field->label)->filter(fn ($l) => filled($l))->isEmpty() ? '' : $field->displayLabel(), 'columns' => [[]]],
                FieldType::ColumnBreak => $tabs[$t]['sections'][$s]['columns'][] = [],
                default => self::isVisible($field, $hiddenForUser)
                    ? $tabs[$t]['sections'][$s]['columns'][$c][] = $field->fieldtype === FieldType::Table
                        ? self::table($docType, $field, $listed, $tableActions[$field->fieldname] ?? [], $hiddenForUser) + (in_array($field->fieldname, $inline, true) ? ['inline' => true] : [])
                        : self::choice($choices[$field->fieldname] ?? null) + self::field($field, in_array($field->fieldname, $listed, true))
                    : null,
            };
        }

        // A form that starts with a tab has nothing before it: the ID goes in that first tab.
        if (count($tabs) > 1 && array_filter($tabs[0]['sections'], fn (array $s) => array_filter($s['columns'])) === []) {
            array_shift($tabs);
        }

        if ($identity = self::identity($docType, $operation, $namingPatterns)) {
            array_unshift($tabs[0]['sections'][0]['columns'][0], $identity);
        }

        // Empty columns, sections and tabs (everything in them hidden) disappear.
        $sections = fn (array $tab) => array_values(array_filter(
            array_map(fn (array $section) => ['label' => $section['label'], 'columns' => array_values(array_filter($section['columns']))], $tab['sections']),
            fn (array $section) => $section['columns'] !== [],
        ));
        $tabs = array_values(array_filter(
            array_map(fn (array $tab) => ['label' => $tab['label'], 'sections' => $sections($tab)], $tabs),
            fn (array $tab) => $tab['sections'] !== [],
        ));

        if (count($tabs) > 1 && $tabs[0]['label'] === null) {
            $tabs[0]['label'] = __('Details');
        }

        return $tabs;
    }

    /**
     * @param  bool  $listed  its choices come from the doc type (DocumentController::fieldOptions): a dropdown even for text
     * @return array<string, mixed> one input
     */
    public static function field(DocField $field, bool $listed = false): array
    {
        return array_filter([
            'name' => $field->fieldname,
            'label' => $field->displayLabel(),
            'type' => $field->fieldtype->value,
            'required' => (bool) $field->is_required,
            'readOnly' => (bool) $field->is_read_only,
            'help' => $field->displayDescription(),
            'maxLength' => in_array($field->fieldtype, [FieldType::Data, FieldType::Email, FieldType::Phone, FieldType::Password], true)
                ? ($field->length ?? $field->fieldtype->defaultLength()) : null,
            'options' => $field->fieldtype === FieldType::Select
                ? collect($field->selectChoices())->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])->values()->all() : null,
            'link' => $field->linkTarget(),
            'needs' => $field->linkFilterFields() ?: null,
            'fetchFrom' => $field->fetch_from,
            'translatable' => (bool) $field->is_translatable,
            'listed' => $listed,
        ], fn ($v) => $v !== null && $v !== false) + ['required' => (bool) $field->is_required, 'readOnly' => (bool) $field->is_read_only];
    }

    /**
     * A question in place of a field (DocumentController::formChoices).
     *
     * @return array<string, mixed>
     */
    private static function choice(?array $choice): array
    {
        return $choice === null ? [] : ['type' => 'choice', 'label' => $choice['label'], 'help' => null,
            'choices' => array_map(fn (array $o) => ['when' => (object) $o['when'], 'sets' => (object) $o['sets']] + $o + ['shows' => []], $choice['options'])];
    }

    /**
     * Child rows as an editable table; the columns come from the child doc type.
     *
     * @param  list<string>  $listed  DocumentController::optionFields()
     * @param  list<FormAction>  $actions  buttons over the table
     * @param  list<string>  $hiddenForUser  columns the user hides, as "table.column"
     */
    private static function table(DocType $docType, DocField $field, array $listed = [], array $actions = [], array $hiddenForUser = []): array
    {
        $child = $docType->childDocType($field);
        $fields = $child->dataFields()->reject(fn (DocField $f) => $f->is_hidden || (! $f->is_required && in_array($field->fieldname.'.'.$f->fieldname, $hiddenForUser, true)))->values();
        // Like ERPNext's grid: when the line type marks "in list view" fields, the table shows those
        // (other values, e.g. a computed rate, are filled in by the document's rules), and each row
        // opens to show all its fields.
        $columns = $fields->contains('in_list_view', true) ? $fields->filter(fn (DocField $f) => $f->in_list_view || $f->is_required)->values() : $fields;

        $isListed = fn (DocField $f) => in_array($field->fieldname.'.'.$f->fieldname, $listed, true);

        $filledBy = collect($actions)->first(fn (FormAction $a) => $a->onChange !== null);
        $buttons = array_values(array_filter($actions, fn (FormAction $a) => $a->onChange === null));
        $input = fn (DocField $f) => self::field($f, $isListed($f)) + (in_array($f->fieldname, $filledBy->fixed ?? [], true) ? ['fixed' => true] : []);

        return self::field($field) + [
            'columns' => $columns->map($input)->all(),
            'rowFields' => $fields->map($input)->all(),
        ] + ($buttons ? ['actions' => array_map(fn (FormAction $a) => ['name' => $a->name, 'label' => $a->label], $buttons)] : [])
            + (($clears = $docType->controllerInstance()->rowClears()[$field->fieldname] ?? []) ? ['clears' => $clears] : [])
            + ($filledBy ? ['filledBy' => ['field' => $filledBy->onChange, 'action' => $filledBy->name]] : []);
    }

    /** Required fields are always shown; optional ones can be hidden globally or by the user. */
    private static function isVisible(DocField $field, array $hiddenForUser): bool
    {
        return $field->is_required || (! $field->is_hidden && ! in_array($field->fieldname, $hiddenForUser, true));
    }

    /** The document number / ID field, depending on the naming rule. */
    private static function identity(DocType $docType, string $operation, array $namingPatterns): ?array
    {
        return match (true) {
            $docType->naming_rule === NamingRule::ManualOrSeries => ['name' => 'name', 'label' => __('ID'), 'type' => 'data', 'required' => false,
                'readOnly' => $operation === 'edit', 'maxLength' => 140]
                + ($operation === 'create' && $namingPatterns ? ['help' => __('Leave empty to number it automatically.')] : []),
            $docType->naming_rule === NamingRule::Series && $operation === 'edit' => ['name' => 'name', 'label' => __('Number'), 'type' => 'data', 'required' => false, 'readOnly' => true],
            $docType->naming_rule === NamingRule::Series && count($namingPatterns) > 1 => ['name' => 'naming_pattern', 'label' => __('Numbering'), 'type' => 'select',
                'required' => true, 'readOnly' => false, 'options' => array_map(fn (string $p) => ['value' => $p, 'label' => $p], $namingPatterns)],
            default => null,
        };
    }
}
