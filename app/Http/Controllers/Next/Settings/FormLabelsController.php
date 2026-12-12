<?php

namespace App\Http\Controllers\Next\Settings;

use App\Frontend\Paged;
use App\Frontend\ReactUrl;
use App\Metadata\FieldType;
use App\Models\DocField;
use App\Models\DocType;
use App\Models\Language;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → Form labels (spec §4.3): this company's labels in each language,
 * custom fields included. Standard labels come translated from Zanix; a value
 * here replaces it for this company only. Administrators only.
 */
final class FormLabelsController
{
    public function index(Request $request): Response
    {
        $languages = $this->languages();
        $search = trim($request->string('search')->toString());

        $fields = DocField::query()->with('docType')
            ->where('is_archived', false)
            ->where('fieldtype', '!=', FieldType::ColumnBreak->value)
            ->when($request->integer('form'), fn ($q, $form) => $q->where('doc_type_id', $form))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->whereRaw("label->>'en' ilike ?", ['%'.$search.'%'])
                ->orWhere('fieldname', 'ilike', '%'.$search.'%')))
            ->orderBy('doc_type_id')->orderBy('position')->orderBy('id')
            ->paginate(50)->withQueryString();

        return Inertia::render('Settings/FormLabels', [
            'languages' => $languages->map(fn (Language $l) => ['code' => $l->code, 'name' => $l->native_name, 'dir' => $l->direction])->values()->all(),
            'fields' => Paged::of($fields, fn (DocField $f) => [
                'id' => $f->id,
                'form' => $f->docType->displayLabel(),
                'english' => $f->label['en'] ?? $f->fieldname,
                'custom' => (bool) $f->is_custom,
                'labels' => $languages->mapWithKeys(fn (Language $l) => [$l->code => $f->label[$l->code] ?? ''])->all(),
                // What the form shows when the box is empty: Zanix's own translation.
                'zanix' => $languages->mapWithKeys(fn (Language $l) => [$l->code => __($f->label['en'] ?? '', [], $l->code)])->all(),
                'saveUrl' => ReactUrl::to("settings/form-labels/{$f->id}", absolute: false),
            ]),
            'forms' => DocType::query()->orderBy('id')->get()->map(fn (DocType $d) => ['value' => (string) $d->id, 'label' => $d->displayLabel()])->values()->all(),
            'filters' => ['form' => $request->string('form')->toString(), 'search' => $search],
        ]);
    }

    /** One label in one language, saved as the administrator leaves the box. */
    public function update(Request $request, string $subdomain, int $id): JsonResponse
    {
        $data = $request->validate([
            'locale' => ['required', 'string', Rule::in($this->languages()->pluck('code')->all())],
            'value' => ['nullable', 'string', 'max:140'],
        ], [], ['value' => __('Label')]);

        $field = DocField::query()->findOrFail($id);
        $field->translateLabel($data['locale'], $data['value'] ?? null);

        return response()->json(['value' => $field->label[$data['locale']] ?? '']);
    }

    /** @return Collection<int, Language> the enabled languages other than English */
    private function languages(): Collection
    {
        return Language::enabled()->where('code', '!=', 'en')->values();
    }
}
