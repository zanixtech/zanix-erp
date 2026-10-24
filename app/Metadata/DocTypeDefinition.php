<?php

namespace App\Metadata;

/**
 * A document type declared in code by a module (ERPNext "DocType" JSON).
 * Its table is created by the module's normal migrations; this definition
 * is synced into doc_types/doc_fields by {@see MetadataSync}.
 */
final class DocTypeDefinition
{
    private string $module = 'core';

    private string $label;

    private NamingRule $namingRule = NamingRule::None;

    private ?string $titleField = null;

    private ?string $subtitleField = null;

    private ?string $enabledField = null;

    private ?string $dateField = null;

    private ?string $totalField = null;

    private bool $companyScoped = false;

    private bool $child = false;

    private bool $submittable = false;

    /** @var class-string<DocumentController>|null */
    private ?string $controller = null;

    private bool $allowCustomFields = true;

    /** @var list<FieldDefinition> */
    private array $fields = [];

    private function __construct(public readonly string $name, public readonly string $table)
    {
        $this->label = (string) str($name)->headline();
    }

    public static function make(string $name, string $table): self
    {
        return new self($name, $table);
    }

    public function module(string $module): self
    {
        $this->module = $module;

        return $this;
    }

    public function label(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    public function naming(NamingRule $rule): self
    {
        $this->namingRule = $rule;

        return $this;
    }

    public function titleField(string $fieldname): self
    {
        $this->titleField = $fieldname;

        return $this;
    }

    /** Shown after the title when choosing this record in a link, e.g. "IQD · Iraqi Dinar". */
    public function subtitleField(string $fieldname): self
    {
        $this->subtitleField = $fieldname;

        return $this;
    }

    /** A yes/no field: only records where it is on are offered in links. */
    public function enabledField(string $fieldname): self
    {
        $this->enabledField = $fieldname;

        return $this;
    }

    public function dateField(string $fieldname): self
    {
        $this->dateField = $fieldname;

        return $this;
    }

    /** The amount printed "in words" (spec §4.6), e.g. grand_total. */
    public function totalField(string $fieldname): self
    {
        $this->totalField = $fieldname;

        return $this;
    }

    public function companyScoped(bool $scoped = true): self
    {
        $this->companyScoped = $scoped;

        return $this;
    }

    /**
     * Rows inside other documents. The table needs parent_type, parent_id,
     * parent_field and idx columns.
     */
    public function child(bool $child = true): self
    {
        $this->child = $child;

        return $this;
    }

    /**
     * Draft → Submitted → Cancelled → Amended (spec §4.12). The table needs
     * docstatus and amended_from columns, and the doc type a number (name).
     */
    public function submittable(bool $submittable = true): self
    {
        $this->submittable = $submittable;

        return $this;
    }

    /** @param class-string<DocumentController> $controller */
    public function controller(string $controller): self
    {
        $this->controller = $controller;

        return $this;
    }

    public function isChild(): bool
    {
        return $this->child;
    }

    public function allowCustomFields(bool $allow = true): self
    {
        $this->allowCustomFields = $allow;

        return $this;
    }

    /** @param list<FieldDefinition> $fields */
    public function fields(array $fields): self
    {
        $this->fields = $fields;

        return $this;
    }

    /** @return list<FieldDefinition> */
    public function getFields(): array
    {
        return $this->fields;
    }

    /** @return array<string, mixed> */
    public function toAttributes(): array
    {
        return [
            'name' => $this->name,
            'table_name' => $this->table,
            'module' => $this->module,
            'label' => ['en' => $this->label],
            'naming_rule' => $this->namingRule,
            'title_field' => $this->titleField,
            'subtitle_field' => $this->subtitleField,
            'enabled_field' => $this->enabledField,
            'date_field' => $this->dateField,
            'total_field' => $this->totalField,
            'is_company_scoped' => $this->companyScoped,
            'is_child' => $this->child,
            'is_submittable' => $this->submittable,
            'controller' => $this->controller,
            'allow_custom_fields' => $this->allowCustomFields,
        ];
    }
}
