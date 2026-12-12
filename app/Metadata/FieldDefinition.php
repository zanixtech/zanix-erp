<?php

namespace App\Metadata;

/** A standard field declared in code by a module. Synced into doc_fields. */
final class FieldDefinition
{
    private string $label;

    private ?string $description = null;

    private ?string $options = null;

    /** @var array<string, mixed>|null */
    private ?array $linkFilters = null;

    private ?string $fetchFrom = null;

    private ?int $length = null;

    private ?string $default = null;

    private bool $required = false;

    private bool $unique = false;

    private bool $indexed = false;

    private bool $readOnly = false;

    private bool $inListView = false;

    private bool $inFilter = false;

    private bool $inSearch = false;

    private bool $translatable = false;

    private bool $hidden = false;

    private function __construct(public readonly string $fieldname, public readonly FieldType $type, ?string $label)
    {
        $this->label = $label ?? (string) str($fieldname)->headline();
    }

    public static function make(string $fieldname, FieldType $type, ?string $label = null): self
    {
        return new self($fieldname, $type, $label);
    }

    public static function data(string $fieldname, ?string $label = null): self
    {
        return new self($fieldname, FieldType::Data, $label);
    }

    public static function link(string $fieldname, string $docType, ?string $label = null): self
    {
        return (new self($fieldname, FieldType::Link, $label))->options($docType);
    }

    /** Rows of a child doc type, e.g. Field::table('items', 'sales_invoice_item'). */
    public static function table(string $fieldname, string $childDocType, ?string $label = null): self
    {
        return (new self($fieldname, FieldType::Table, $label))->options($childDocType);
    }

    /** @param list<string> $choices */
    public static function select(string $fieldname, array $choices, ?string $label = null): self
    {
        return (new self($fieldname, FieldType::Select, $label))->options(implode("\n", $choices));
    }

    public static function section(string $fieldname, ?string $label = null): self
    {
        return new self($fieldname, FieldType::SectionBreak, $label);
    }

    public static function column(string $fieldname): self
    {
        return new self($fieldname, FieldType::ColumnBreak, '');
    }

    public static function tab(string $fieldname, ?string $label = null): self
    {
        return new self($fieldname, FieldType::TabBreak, $label);
    }

    public function description(string $description): self
    {
        $this->description = $description;

        return $this;
    }

    public function options(string $options): self
    {
        $this->options = $options;

        return $this;
    }

    /**
     * Limits what a link offers. Values are literal, or "$field" for a value of
     * this document (in a line: of its parent), e.g.
     * ['is_group' => false, 'company_id' => '$company_id'].
     *
     * @param  array<string, mixed>  $filters
     */
    public function linkFilters(array $filters): self
    {
        $this->linkFilters = $filters;

        return $this;
    }

    /**
     * Filled from the record another link of this document points at, as in
     * ERPNext: "customer_id.territory_id" takes the chosen customer's
     * territory. It can still be changed on the document.
     */
    public function fetchFrom(string $linkFieldAndColumn): self
    {
        $this->fetchFrom = $linkFieldAndColumn;

        return $this;
    }

    public function length(int $length): self
    {
        $this->length = $length;

        return $this;
    }

    public function default(string $value): self
    {
        $this->default = $value;

        return $this;
    }

    public function required(bool $required = true): self
    {
        $this->required = $required;

        return $this;
    }

    public function unique(bool $unique = true): self
    {
        $this->unique = $unique;

        return $this;
    }

    public function indexed(bool $indexed = true): self
    {
        $this->indexed = $indexed;

        return $this;
    }

    public function readOnly(bool $readOnly = true): self
    {
        $this->readOnly = $readOnly;

        return $this;
    }

    public function inListView(bool $inListView = true): self
    {
        $this->inListView = $inListView;

        return $this;
    }

    public function inFilter(bool $inFilter = true): self
    {
        $this->inFilter = $inFilter;

        return $this;
    }

    /** Kept out of forms and tables, e.g. the link from an invoice line to its order line. */
    public function hidden(bool $hidden = true): self
    {
        $this->hidden = $hidden;

        return $this;
    }

    /** A value per language (spec §4.3), e.g. an item's Arabic name; the main value stays in the document. */
    public function translatable(bool $translatable = true): self
    {
        $this->translatable = $translatable;

        return $this;
    }

    public function inSearch(bool $inSearch = true): self
    {
        $this->inSearch = $inSearch;

        return $this;
    }

    /** @return array<string, mixed> doc_fields attributes, except doc_type_id and position */
    public function toAttributes(): array
    {
        return [
            'fieldname' => $this->fieldname,
            'fieldtype' => $this->type,
            'label' => ['en' => $this->label],
            'description' => $this->description === null ? null : ['en' => $this->description],
            'options' => $this->options,
            'link_filters' => $this->linkFilters,
            'fetch_from' => $this->fetchFrom,
            'length' => $this->length,
            'default_value' => $this->default,
            'is_required' => $this->required,
            'is_unique' => $this->unique,
            // Links, unique and filterable/searchable fields are always indexed (spec §3).
            'is_indexed' => $this->type->isIndexable()
                && ($this->indexed || $this->unique || $this->inFilter || $this->inSearch || $this->type === FieldType::Link),
            'is_read_only' => $this->readOnly,
            'in_list_view' => $this->inListView,
            'in_filter' => $this->inFilter,
            'in_search' => $this->inSearch,
            'is_translatable' => $this->translatable,
            'is_hidden' => $this->hidden,
        ];
    }
}
