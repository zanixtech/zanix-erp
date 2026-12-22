<?php

namespace App\Metadata;

use Illuminate\Database\Schema\Blueprint;

/**
 * Field types of the metadata core. Each data type maps to a real, indexable
 * PostgreSQL column (spec §4.2: no unindexed EAV/JSON storage). Names follow
 * ERPNext's fieldtypes (Data, Currency, Link, Section Break ...) so ERPNext
 * metadata maps one to one (spec §9.4).
 */
enum FieldType: string
{
    case Data = 'data';
    case Text = 'text';
    case Int = 'int';
    case Float = 'float';
    case Currency = 'currency';
    case Check = 'check';
    case Date = 'date';
    case Datetime = 'datetime';
    case Select = 'select';
    case Link = 'link';
    case Email = 'email';
    case Phone = 'phone';
    // Typed but never shown, e.g. a manager's approval PIN (the controller clears it).
    case Password = 'password';

    // Rows of a child doc type (options = child doc type name); no column on the parent.
    case Table = 'table';

    // Layout only: no column.
    case SectionBreak = 'section_break';
    case ColumnBreak = 'column_break';
    case TabBreak = 'tab_break';

    public function label(): string
    {
        return match ($this) {
            self::Data => __('Text (one line)'),
            self::Text => __('Text (several lines)'),
            self::Int => __('Whole number'),
            self::Float => __('Decimal number'),
            self::Currency => __('Money amount'),
            self::Check => __('Yes / No'),
            self::Date => __('Date'),
            self::Datetime => __('Date and time'),
            self::Select => __('Choice from a list'),
            self::Link => __('Link to another record'),
            self::Email => __('Email address'),
            self::Phone => __('Phone number'),
            self::Password => __('Secret (hidden while typing)'),
            self::Table => __('Table of rows'),
            self::SectionBreak => __('Section'),
            self::ColumnBreak => __('Column'),
            self::TabBreak => __('Tab'),
        };
    }

    public function isLayout(): bool
    {
        return in_array($this, [self::SectionBreak, self::ColumnBreak, self::TabBreak], true);
    }

    public function hasColumn(): bool
    {
        return ! $this->isLayout() && $this !== self::Table;
    }

    /** Types that make sense to index for filtering and sorting. */
    public function isIndexable(): bool
    {
        return $this->hasColumn() && $this !== self::Text && $this !== self::Password;
    }

    public function defaultLength(): ?int
    {
        return match ($this) {
            self::Data, self::Select, self::Email, self::Password => 140,
            self::Phone => 40,
            default => null,
        };
    }

    /** Adds the column for this type. All columns are nullable: "required" is enforced on save. */
    public function addColumn(Blueprint $table, string $column, ?int $length = null): void
    {
        $definition = match ($this) {
            self::Data, self::Select, self::Email, self::Phone, self::Password => $table->string($column, $length ?? $this->defaultLength()),
            self::Text => $table->text($column),
            self::Int => $table->bigInteger($column),
            self::Float => $table->decimal($column, 21, 9),
            self::Currency => $table->decimal($column, 21, 3), // money is stored exactly to 3 decimals (spec §6.1)
            self::Check => $table->boolean($column)->default(false),
            self::Date => $table->date($column),
            self::Datetime => $table->timestamp($column),
            self::Link => $table->unsignedBigInteger($column),
            default => throw new \LogicException("Field type {$this->value} has no column."),
        };

        if ($this !== self::Check) {
            $definition->nullable();
        }
    }

    /** Eloquent cast for values of this type. */
    public function cast(): ?string
    {
        return match ($this) {
            self::Int, self::Link => 'integer',
            self::Float => 'decimal:9',
            self::Currency => 'decimal:3',
            self::Check => 'boolean',
            self::Date => 'date:Y-m-d',
            self::Datetime => 'datetime',
            default => null,
        };
    }

    /** @return array<int, mixed> Laravel validation rules for the value itself. */
    public function rules(?int $length = null): array
    {
        return match ($this) {
            self::Data, self::Select, self::Phone, self::Password => ['string', 'max:'.($length ?? $this->defaultLength())],
            self::Email => ['email', 'max:'.($length ?? $this->defaultLength())],
            self::Text => ['string', 'max:65535'],
            self::Int, self::Link => ['integer', 'min:-9223372036854775808', 'max:9223372036854775807'],
            self::Float => ['numeric', 'decimal:0,9', new NumberFits(12)],
            self::Currency => ['numeric', 'decimal:0,3', new NumberFits(18)],
            self::Check => ['boolean'],
            self::Date => ['date_format:Y-m-d'],
            self::Datetime => ['date'],
            default => [],
        };
    }

    /** @return array<string, string> types a customer can choose for a custom field */
    public static function dataTypeOptions(): array
    {
        $options = [];
        foreach (self::cases() as $type) {
            if ($type === self::Table || $type === self::Password) {
                continue; // tables need a child doc type; secrets would be stored as plain text
            }

            $options[$type->value] = $type->label();
        }

        return $options;
    }
}
