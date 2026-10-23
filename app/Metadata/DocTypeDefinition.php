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

    private ?string $dateField = null;

    private bool $companyScoped = false;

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

    public function dateField(string $fieldname): self
    {
        $this->dateField = $fieldname;

        return $this;
    }

    public function companyScoped(bool $scoped = true): self
    {
        $this->companyScoped = $scoped;

        return $this;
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
            'date_field' => $this->dateField,
            'is_company_scoped' => $this->companyScoped,
            'allow_custom_fields' => $this->allowCustomFields,
        ];
    }
}
