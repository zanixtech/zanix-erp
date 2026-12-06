<?php

namespace App\Forms;

use App\Metadata\LinkOptions;
use Closure;

/**
 * One field of a small form that isn't a document: a report's filters, or the
 * questions a document's button asks first (spec §3, §4.2). Declared once in
 * the business code, with no UI framework in it; the screen shows it, today
 * as a Filament field (App\Filament\Forms\FilamentInputs) and on React screens
 * from toArray().
 *
 * Closures that depend on the other fields get all the form's values, keyed
 * by field name.
 */
final class Input
{
    public const TEXT = 'text';

    public const TEXTAREA = 'textarea';

    public const EMAIL = 'email';

    public const NUMBER = 'number';

    public const DATE = 'date';

    public const SELECT = 'select';

    public const TOGGLE = 'toggle';

    public const FILE = 'file';

    public bool $required = false;

    public ?string $help = null;

    public mixed $default = null;

    /** @var array<string|int, string>|Closure(array<string, mixed>): array<string|int, string>|null */
    public array|Closure|null $options = null;

    /** Search this doc type's records instead of listing options (e.g. "customer"). */
    public ?string $link = null;

    public bool $searchable = false;

    /** A choice must be made: no empty option. */
    public bool $noEmptyOption = false;

    /** @var (Closure(array<string, mixed>): bool)|null */
    public ?Closure $visibleWhen = null;

    /** A date on or after this other field's date. */
    public ?string $afterOrEqual = null;

    /** @var (Closure(mixed, array<string, mixed>): array<string, mixed>)|null other fields to set when this one changes */
    public ?Closure $onChange = null;

    public int|float|null $min = null;

    public int|float|null $max = null;

    public bool $integer = false;

    public ?int $maxLength = null;

    public ?int $rows = null;

    /** @var list<string> file types (MIME) a file field accepts */
    public array $accept = [];

    /** Where an uploaded file is kept: [disk, directory]. */
    public ?array $storage = null;

    private function __construct(public readonly string $type, public readonly string $name, public readonly string $label) {}

    public static function text(string $name, string $label): self
    {
        return new self(self::TEXT, $name, $label);
    }

    public static function textarea(string $name, string $label, ?int $rows = null): self
    {
        $input = new self(self::TEXTAREA, $name, $label);
        $input->rows = $rows;

        return $input;
    }

    public static function email(string $name, string $label): self
    {
        return new self(self::EMAIL, $name, $label);
    }

    public static function number(string $name, string $label): self
    {
        return new self(self::NUMBER, $name, $label);
    }

    public static function date(string $name, string $label): self
    {
        return new self(self::DATE, $name, $label);
    }

    /** @param  array<string|int, string>|Closure(array<string, mixed>): array<string|int, string>  $options */
    public static function select(string $name, string $label, array|Closure $options = []): self
    {
        $input = new self(self::SELECT, $name, $label);
        $input->options = $options;

        return $input;
    }

    /** A choice of one record of a doc type, found by typing (e.g. a customer). */
    public static function link(string $name, string $label, string $docType): self
    {
        $input = new self(self::SELECT, $name, $label);
        $input->link = $docType;
        $input->searchable = true;

        return $input;
    }

    public static function toggle(string $name, string $label): self
    {
        return new self(self::TOGGLE, $name, $label);
    }

    /** @param  list<string>  $accept */
    public static function file(string $name, string $label, string $disk, string $directory, array $accept = []): self
    {
        $input = new self(self::FILE, $name, $label);
        $input->storage = [$disk, $directory];
        $input->accept = $accept;

        return $input;
    }

    public function required(bool $required = true): self
    {
        $this->required = $required;

        return $this;
    }

    public function help(?string $help): self
    {
        $this->help = $help;

        return $this;
    }

    public function default(mixed $value): self
    {
        $this->default = $value;

        return $this;
    }

    public function searchable(bool $searchable = true): self
    {
        $this->searchable = $searchable;

        return $this;
    }

    public function noEmptyOption(bool $noEmpty = true): self
    {
        $this->noEmptyOption = $noEmpty;

        return $this;
    }

    /** @param  Closure(array<string, mixed>): bool  $when */
    public function visibleWhen(Closure $when): self
    {
        $this->visibleWhen = $when;

        return $this;
    }

    public function afterOrEqual(string $field): self
    {
        $this->afterOrEqual = $field;

        return $this;
    }

    /** @param  Closure(mixed, array<string, mixed>): array<string, mixed>  $changes  returns other fields' new values */
    public function onChange(Closure $changes): self
    {
        $this->onChange = $changes;

        return $this;
    }

    public function min(int|float $min): self
    {
        $this->min = $min;

        return $this;
    }

    public function max(int|float $max): self
    {
        $this->max = $max;

        return $this;
    }

    public function integer(bool $integer = true): self
    {
        $this->integer = $integer;

        return $this;
    }

    public function maxLength(int $length): self
    {
        $this->maxLength = $length;

        return $this;
    }

    /** @param  array<string, mixed>  $values */
    public function isVisible(array $values): bool
    {
        return $this->visibleWhen === null || (bool) ($this->visibleWhen)($values);
    }

    /**
     * The options for the current values; a link field lists the chosen record only (more are found by searching).
     *
     * @param  array<string, mixed>  $values
     * @return array<string|int, string>
     */
    public function optionsFor(array $values): array
    {
        if ($this->link !== null) {
            $chosen = $values[$this->name] ?? null;
            $label = filled($chosen) ? app(LinkOptions::class)->label($this->link, $chosen) : null;

            return $label !== null ? [$chosen => $label] : [];
        }

        return $this->options instanceof Closure ? ($this->options)($values) : ($this->options ?? []);
    }

    /**
     * For a React screen: the field as it stands with these values.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function toArray(array $values): array
    {
        return [
            'type' => $this->type,
            'name' => $this->name,
            'label' => $this->label,
            'required' => $this->required,
            'visible' => $this->isVisible($values),
        ] + array_filter([
            'help' => $this->help,
            'default' => $this->default instanceof Closure ? ($this->default)() : $this->default,
            'options' => $this->type === self::SELECT
                ? collect($this->optionsFor($values))->map(fn ($label, $value) => ['value' => (string) $value, 'label' => (string) $label])->values()->all() : null,
            'link' => $this->link,
            'searchable' => $this->searchable,
            'noEmptyOption' => $this->noEmptyOption,
            'afterOrEqual' => $this->afterOrEqual,
            'live' => $this->onChange !== null,
            'min' => $this->min,
            'max' => $this->max,
            'integer' => $this->integer,
            'maxLength' => $this->maxLength,
            'rows' => $this->rows,
            'accept' => $this->accept ?: null,
        ], fn ($v) => $v !== null && $v !== false);
    }

    /**
     * The values after one field changed: its onChange sets the fields that follow from it.
     *
     * @param  list<self>  $inputs
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function changed(array $inputs, string $field, array $values): array
    {
        foreach ($inputs as $input) {
            if ($input->name === $field && $input->onChange) {
                return array_replace($values, ($input->onChange)($values[$field] ?? null, $values));
            }
        }

        return $values;
    }
}
