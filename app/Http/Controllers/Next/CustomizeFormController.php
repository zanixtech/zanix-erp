<?php

namespace App\Http\Controllers\Next;

use App\Documents\FormLayout;
use App\Frontend\ReactUrl;
use App\Metadata\CustomFieldManager;
use App\Metadata\DefaultScope;
use App\Metadata\FieldDefaults;
use App\Metadata\FieldType;
use App\Metadata\LinkOptions;
use App\Models\Company;
use App\Models\DocField;
use App\Models\DocType;
use App\Models\User;
use App\Notices\Notice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Customize form (spec §4.2): administrators add custom fields, rename,
 * reorder, make optional fields required or hidden, and set defaults for a
 * whole company, without code. Like ERPNext's "Customize Form".
 */
final class CustomizeFormController
{
    public function __construct(private readonly CustomFieldManager $fields, private readonly FieldDefaults $defaults) {}

    public function show(Request $request, string $subdomain, string $doctype): Response
    {
        $docType = $this->docType($doctype);
        /** @var User $user */
        $user = $request->user();
        $removed = $request->boolean('removed');
        $base = $this->base($docType);
        $companies = Company::query()->orderBy('name')->get();
        $defaultFields = $docType->dataFields()->reject(fn (DocField $f) => $f->is_read_only || $f->fieldname === 'company_id' || $f->fieldtype === FieldType::Password)->values();
        $companyDefaults = $companies->mapWithKeys(fn (Company $c) => [(string) $c->id => (object) $this->defaults->at($docType, DefaultScope::Company, $c->id)]);

        return Inertia::render('Settings/CustomizeForm', [
            'docType' => ['name' => $docType->name, 'label' => $docType->displayLabel(), 'allowCustom' => (bool) $docType->allow_custom_fields],
            'removed' => $removed,
            'fields' => $docType->fields()->where('is_archived', $removed)->orderBy('position')->get()->map(fn (DocField $f) => $this->row($f, $base))->values()->all(),
            'fieldTypes' => collect(FieldType::dataTypeOptions())->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])->values()->all(),
            'linkTargets' => DocType::query()->where('is_child', false)->orderBy('id')->get()
                ->map(fn (DocType $d) => ['value' => $d->name, 'label' => $d->displayLabel()])->values()->all(),
            'placeAfter' => $docType->fields()->where('is_archived', false)->orderBy('position')->get()
                ->map(fn (DocField $f) => ['value' => $f->fieldname, 'label' => $f->displayLabel().' ('.$f->fieldname.')'])->values()->all(),
            'companies' => $companies->map(fn (Company $c) => ['value' => (string) $c->id, 'label' => $c->name])->all(),
            'company' => (string) ($user->currentCompany()?->id ?? $companies->first()?->id ?? ''),
            'defaultFields' => $defaultFields->map(fn (DocField $f) => ['required' => false] + FormLayout::field($f))->all(),
            'companyDefaults' => $companyDefaults,
            'linkLabels' => $this->linkLabels($defaultFields, $companyDefaults),
            'urls' => [
                'self' => $base,
                'list' => '/next/d/'.$docType->name,
                'links' => '/next/d/'.$docType->name.'/links',
                'add' => $base.'/fields',
                'reorder' => $base.'/order',
                'defaults' => $base.'/defaults',
            ],
        ]);
    }

    public function add(Request $request, string $subdomain, string $doctype): RedirectResponse
    {
        $field = $this->fields->add($this->docType($doctype), $this->input($request, ['label', 'fieldtype', 'options', 'insert_after', 'description', 'default_value', 'is_required', 'in_list_view', 'in_filter', 'is_indexed']));
        Notice::success(__('Field ":label" added.', ['label' => $field->displayLabel()]))->send();

        return back();
    }

    public function update(Request $request, string $subdomain, string $doctype, int $id): RedirectResponse
    {
        $this->fields->edit($this->field($doctype, $id), $this->input($request, ['label', 'description', 'default_value', 'options', 'is_required', 'is_hidden', 'in_list_view', 'in_filter', 'is_indexed']));
        Notice::success(__('Field saved.'))->send();

        return back();
    }

    public function remove(string $subdomain, string $doctype, int $id): RedirectResponse
    {
        $field = $this->field($doctype, $id);
        $this->fields->archive($field);
        Notice::success(__('":label" is removed. Its data is kept; show removed fields to restore it.', ['label' => $field->displayLabel()]))->send();

        return back();
    }

    public function restore(string $subdomain, string $doctype, int $id): RedirectResponse
    {
        $field = $this->field($doctype, $id);
        $this->fields->restore($field);
        Notice::success(__('":label" is back on the form.', ['label' => $field->displayLabel()]))->send();

        return back();
    }

    public function reorder(Request $request, string $subdomain, string $doctype): RedirectResponse
    {
        $docType = $this->docType($doctype);
        $order = $request->validate(['order' => ['required', 'array'], 'order.*' => ['string']])['order'];
        $known = $docType->fields()->pluck('fieldname')->all();
        abort_if(array_diff($order, $known) !== [], 422, __('The form changed while you were moving fields. Reload the page and try again.'));

        $this->fields->reorder($docType, array_values($order));

        return back();
    }

    public function companyDefaults(Request $request, string $subdomain, string $doctype): RedirectResponse
    {
        $docType = $this->docType($doctype);
        $data = $request->validate([
            'company_id' => ['required', 'integer', 'exists:companies,id'],
            'defaults' => ['array'],
        ], [], ['company_id' => __('Company')]);

        $this->defaults->saveForm($docType, DefaultScope::Company, (int) $data['company_id'], $data['defaults'] ?? [], ['company_id']);
        Notice::success(__('Company defaults saved.'))->send();

        return back();
    }

    private function docType(string $name): DocType
    {
        $docType = DocType::named($name);
        abort_if($docType->is_child, 404);

        return $docType;
    }

    private function field(string $doctype, int $id): DocField
    {
        return $this->docType($doctype)->fields()->whereKey($id)->firstOrFail();
    }

    private function base(DocType $docType): string
    {
        return ReactUrl::to('customize-form/'.$docType->name, absolute: false);
    }

    /**
     * The inputs, with empty boxes as nothing and ticks as true or false.
     *
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function input(Request $request, array $keys): array
    {
        $data = [];
        foreach ($keys as $key) {
            if (! $request->exists($key)) {
                continue;
            }
            $value = $request->input($key);
            $data[$key] = str_starts_with($key, 'is_') || str_starts_with($key, 'in_')
                ? filter_var($value, FILTER_VALIDATE_BOOL)
                : (is_string($value) && trim($value) === '' ? null : $value);
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function row(DocField $f, string $base): array
    {
        $type = $f->fieldtype;
        $columnBreak = $type === FieldType::ColumnBreak;

        return [
            'id' => $f->id,
            'fieldname' => $f->fieldname,
            'label' => $columnBreak ? __('Column') : $f->displayLabel(),
            'type' => $type->value,
            'typeLabel' => $type->label(),
            'layout' => $type->isLayout(),
            'columnBreak' => $columnBreak,
            'required' => (bool) $f->is_required,
            'hidden' => (bool) $f->is_hidden,
            'inList' => (bool) $f->in_list_view,
            'filter' => (bool) $f->in_filter,
            'custom' => (bool) $f->is_custom,
            'archived' => (bool) $f->is_archived,
            'hasColumn' => $type->hasColumn(),
            'canIndex' => $f->is_custom && $type->isIndexable(),
            'filterLocked' => ! $f->is_custom && ! $f->is_indexed,
            'editsChoices' => $f->is_custom && $type === FieldType::Select,
            'values' => [
                'label' => $f->label['en'] ?? $f->displayLabel(),
                'description' => $f->description['en'] ?? '',
                'default_value' => (string) ($f->default_value ?? ''),
                'options' => (string) ($f->options ?? ''),
                'is_required' => (bool) $f->is_required,
                'is_hidden' => (bool) $f->is_hidden,
                'in_list_view' => (bool) $f->in_list_view,
                'in_filter' => (bool) $f->in_filter,
                'is_indexed' => (bool) $f->is_indexed,
            ],
            'url' => "{$base}/fields/{$f->id}",
        ];
    }

    /**
     * Names for the records chosen as company defaults, so link boxes show names, not numbers.
     *
     * @param  Collection<int, DocField>  $fields
     * @param  Collection<string, object>  $defaults
     * @return array<string, array<string, string>> field => [id => name]
     */
    private function linkLabels(Collection $fields, Collection $defaults): array
    {
        $labels = [];
        foreach ($fields->where('fieldtype', FieldType::Link) as $field) {
            foreach ($defaults as $values) {
                $id = ((array) $values)[$field->fieldname] ?? null;
                if (filled($id)) {
                    $labels[$field->fieldname][(string) $id] = (string) (app(LinkOptions::class)->label((string) $field->linkTarget(), $id) ?? $id);
                }
            }
        }

        return $labels;
    }
}
