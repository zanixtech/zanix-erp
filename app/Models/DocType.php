<?php

namespace App\Models;

use App\Metadata\DocStatus;
use App\Metadata\DocTypeMemory;
use App\Metadata\DocumentController;
use App\Metadata\FieldType;
use App\Metadata\NamingRule;
use App\Support\Translatable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property string $table_name
 * @property string $module
 * @property array<string, string> $label
 * @property NamingRule $naming_rule
 * @property string|null $title_field
 * @property string|null $subtitle_field
 * @property string|null $enabled_field
 * @property string|null $date_field
 * @property string|null $total_field
 * @property bool $is_company_scoped
 * @property bool $is_child
 * @property bool $is_submittable
 * @property class-string<DocumentController>|null $controller
 * @property bool $allow_custom_fields
 * @property-read Collection<int, DocField> $fields
 */
#[Fillable(['name', 'table_name', 'module', 'label', 'naming_rule', 'title_field', 'subtitle_field', 'enabled_field', 'date_field', 'total_field', 'is_company_scoped', 'is_child', 'is_submittable', 'controller', 'allow_custom_fields'])]
class DocType extends Model
{
    protected $casts = [
        'label' => 'array',
        'naming_rule' => NamingRule::class,
        'is_company_scoped' => 'boolean',
        'is_child' => 'boolean',
        'is_submittable' => 'boolean',
        'allow_custom_fields' => 'boolean',
    ];

    public static function named(string $name): self
    {
        return static::query()->with('fields')->where('name', $name)->firstOrFail();
    }

    /** The doc type of that name, or null; remembered for the request (App\Metadata\DocTypeMemory). Its fields are read when first asked for; named() has them at once. */
    public static function byName(?string $name): ?self
    {
        return $name === null ? null : app(DocTypeMemory::class)->get($name);
    }

    /** @return HasMany<DocField, $this> */
    public function fields(): HasMany
    {
        return $this->hasMany(DocField::class)->orderBy('position');
    }

    /** @return HasMany<NamingSeries, $this> */
    public function namingSeries(): HasMany
    {
        return $this->hasMany(NamingSeries::class);
    }

    public function displayLabel(): string
    {
        return Translatable::pick($this->label) ?? (string) str($this->name)->headline();
    }

    /**
     * The sidebar group of a module, the same one its pages use: acronyms stay
     * capitals (POS, CRM, HR), and the name is translated.
     */
    public const MODULE_ACRONYMS = ['pos' => 'POS', 'crm' => 'CRM', 'hr' => 'HR'];

    public static function moduleLabel(string $module): string
    {
        return __(self::MODULE_ACRONYMS[$module] ?? (string) str($module)->headline());
    }

    /** @return Collection<int, DocField> fields that hold data (no layout fields, no archived fields) */
    public function dataFields(): Collection
    {
        return $this->fields->filter(fn (DocField $f) => $f->fieldtype->hasColumn() && ! $f->is_archived)->values();
    }

    /** @return Collection<int, DocField> table fields (child rows) */
    public function tableFields(): Collection
    {
        return $this->fields->filter(fn (DocField $f) => $f->fieldtype === FieldType::Table && ! $f->is_archived)->values();
    }

    public function childDocType(DocField $tableField): self
    {
        return static::byName((string) $tableField->options) ?? throw (new ModelNotFoundException)->setModel(static::class);
    }

    /** The doc type's business rules, or a controller that does nothing. */
    public function controllerInstance(): DocumentController
    {
        return $this->controller ? app($this->controller) : new class extends DocumentController {};
    }

    public function field(string $fieldname): ?DocField
    {
        return $this->fields->firstWhere('fieldname', $fieldname);
    }

    /** @return array<string, string> Eloquent casts for documents of this type */
    public function casts(): array
    {
        $casts = $this->dataFields()
            ->mapWithKeys(fn (DocField $f) => [$f->fieldname => $f->fieldtype->cast()])
            ->filter()
            ->all();

        if ($this->is_submittable) {
            $casts['docstatus'] = DocStatus::class;
        }

        return $casts;
    }

    public function hasNameColumn(): bool
    {
        return $this->naming_rule !== NamingRule::None;
    }

    public function titleColumn(): string
    {
        return $this->title_field ?? ($this->hasNameColumn() ? 'name' : 'id');
    }

    /** A new, empty query on this doc type's table. */
    public function newDocumentQuery(): Builder
    {
        return Document::for($this)->newQuery();
    }
}
