<?php

namespace App\Models;

use App\Metadata\FieldType;
use App\Support\Translatable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $doc_type_id
 * @property string $fieldname
 * @property FieldType $fieldtype
 * @property array<string, string> $label
 * @property array<string, string>|null $description
 * @property string|null $options
 * @property int|null $length
 * @property string|null $default_value
 * @property bool $is_custom
 * @property bool $is_required
 * @property bool $is_unique
 * @property bool $is_indexed
 * @property bool $is_read_only
 * @property bool $is_hidden
 * @property bool $is_archived
 * @property bool $in_list_view
 * @property bool $in_filter
 * @property bool $in_search
 * @property bool $is_translatable
 * @property int $position
 * @property list<string> $customized
 */
#[Fillable([
    'doc_type_id', 'fieldname', 'fieldtype', 'label', 'description', 'options', 'link_filters', 'fetch_from', 'length', 'default_value',
    'is_custom', 'is_required', 'is_unique', 'is_indexed', 'is_read_only', 'is_hidden', 'is_archived',
    'in_list_view', 'in_filter', 'in_search', 'is_translatable', 'position', 'customized',
])]
class DocField extends Model
{
    /** Properties a customer may change on a standard field (ERPNext Property Setter). */
    public const CUSTOMIZABLE = ['label', 'description', 'default_value', 'is_required', 'is_hidden', 'in_list_view', 'in_filter', 'position'];

    protected $casts = [
        'fieldtype' => FieldType::class,
        'label' => 'array',
        'description' => 'array',
        'link_filters' => 'array',
        'length' => 'integer',
        'is_custom' => 'boolean',
        'is_required' => 'boolean',
        'is_unique' => 'boolean',
        'is_indexed' => 'boolean',
        'is_read_only' => 'boolean',
        'is_hidden' => 'boolean',
        'is_archived' => 'boolean',
        'in_list_view' => 'boolean',
        'in_filter' => 'boolean',
        'in_search' => 'boolean',
        'is_translatable' => 'boolean',
        'position' => 'integer',
        'customized' => 'array',
    ];

    protected $attributes = ['customized' => '[]'];

    /** @return BelongsTo<DocType, $this> */
    public function docType(): BelongsTo
    {
        return $this->belongsTo(DocType::class);
    }

    /** This company's label in one language (spec §4.3); empty goes back to Zanix's own translation. */
    public function translateLabel(string $locale, ?string $value): void
    {
        $label = $this->label ?? [];
        if (filled($value)) {
            $label[$locale] = trim($value);
        } else {
            unset($label[$locale]);
        }
        $this->update(['label' => $label]);
    }

    public function displayLabel(): string
    {
        return Translatable::pick($this->label) ?? (string) str($this->fieldname)->headline();
    }

    public function displayDescription(): ?string
    {
        return Translatable::pick($this->description);
    }

    /** @return list<string> */
    public function selectOptions(): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", (string) $this->options)), 'strlen'));
    }

    /** @return array<string, string> option => its label in the screen language (the stored value stays English) */
    public function selectChoices(): array
    {
        return collect($this->selectOptions())->mapWithKeys(fn (string $option) => [$option => __($option)])->all();
    }

    public function linkTarget(): ?string
    {
        return $this->fieldtype === FieldType::Link ? trim((string) $this->options) : null;
    }

    /**
     * Link filters with "$field" values taken from the document.
     *
     * @param  callable(string): mixed  $valueOf
     * @return array<string, mixed>
     */
    public function resolvedLinkFilters(callable $valueOf): array
    {
        $filters = [];
        foreach ($this->link_filters ?? [] as $column => $value) {
            $value = is_string($value) && str_starts_with($value, '$') ? $valueOf(substr($value, 1)) : $value;
            if ($value !== null && $value !== '') {
                $filters[$column] = $value;
            }
        }

        return $filters;
    }

    /** @return list<string> the other fields this link's choices depend on ("$company_id"): the screen asks again when one changes */
    public function linkFilterFields(): array
    {
        return collect($this->link_filters ?? [])->filter(fn ($value) => is_string($value) && str_starts_with($value, '$'))
            ->map(fn (string $value) => substr($value, 1))->unique()->values()->all();
    }

    /** Required fields are always shown; only optional ones can be hidden (spec §4.2). */
    public function canBeHidden(): bool
    {
        return ! $this->is_required;
    }
}
