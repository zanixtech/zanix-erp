<?php

namespace App\Http\Controllers\Next\Settings;

use App\Frontend\ReactUrl;
use App\Metadata\NamingRule;
use App\Metadata\NamingSeriesGenerator;
use App\Models\Company;
use App\Models\DocType;
use App\Models\NamingSeries;
use App\Notices\Notice;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Settings → Naming series: document numbering per company (spec §4.2). Administrators only. */
final class NamingSeriesController
{
    public function index(NamingSeriesGenerator $generator): Response
    {
        return Inertia::render('Settings/NamingSeries', [
            'series' => NamingSeries::query()->with(['docType', 'company'])->orderBy('doc_type_id')->orderBy('id')->get()->map(fn (NamingSeries $s) => [
                'id' => $s->id,
                'docType' => $s->docType->displayLabel(),
                'company' => $s->company?->name,
                'pattern' => $s->pattern,
                'example' => $generator->example($s->pattern, $s->company),
                'isDefault' => (bool) $s->is_default,
                'values' => ['doc_type_id' => (string) $s->doc_type_id, 'company_id' => $s->company_id ? (string) $s->company_id : '', 'pattern' => $s->pattern, 'is_default' => (bool) $s->is_default],
                'url' => ReactUrl::to("settings/naming-series/{$s->id}", absolute: false),
            ])->all(),
            'docTypes' => $this->docTypes()->map(fn (DocType $d) => ['value' => (string) $d->id, 'label' => $d->displayLabel()])->values()->all(),
            'companies' => Company::query()->orderBy('name')->get()->map(fn (Company $c) => ['value' => (string) $c->id, 'label' => $c->name])->all(),
            'help' => NamingSeriesGenerator::help(),
            'saveUrl' => ReactUrl::to('settings/naming-series', absolute: false),
            'exampleUrl' => ReactUrl::to('settings/naming-series/example', absolute: false),
        ]);
    }

    /** How the next number of a pattern looks, while the administrator types it. */
    public function example(Request $request, NamingSeriesGenerator $generator): JsonResponse
    {
        $pattern = $request->string('pattern')->toString();
        $error = $pattern === '' ? null : $generator->patternError($pattern);

        return response()->json([
            'example' => $pattern === '' || $error ? null : $generator->example($pattern, Company::query()->find($request->integer('company_id'))),
            'error' => $error,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        NamingSeries::query()->create($this->input($request));
        Notice::success(__('Saved.'))->send();

        return back();
    }

    public function update(Request $request, string $subdomain, int $id): RedirectResponse
    {
        NamingSeries::query()->findOrFail($id)->update($this->input($request));
        Notice::success(__('Saved.'))->send();

        return back();
    }

    public function destroy(string $subdomain, int $id): RedirectResponse
    {
        NamingSeries::query()->findOrFail($id)->delete();
        Notice::success(__('Deleted.'))->send();

        return back();
    }

    private function docTypes()
    {
        return DocType::query()->where('naming_rule', '!=', NamingRule::None)->orderBy('id')->get();
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        $data = $request->validate([
            'doc_type_id' => ['required', 'integer', Rule::in($this->docTypes()->pluck('id')->all())],
            'company_id' => ['nullable', 'integer', Rule::exists('companies', 'id')],
            'pattern' => ['required', 'string', 'max:140', function (string $attribute, mixed $value, Closure $fail) {
                if ($error = app(NamingSeriesGenerator::class)->patternError((string) $value)) {
                    $fail($error);
                }
            }],
            'is_default' => ['boolean'],
        ], [], ['doc_type_id' => __('Document type'), 'company_id' => __('Company'), 'pattern' => __('Pattern')]);

        return $data + ['company_id' => null, 'is_default' => false];
    }
}
