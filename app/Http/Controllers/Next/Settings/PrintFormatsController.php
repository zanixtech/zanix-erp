<?php

namespace App\Http\Controllers\Next\Settings;

use App\Frontend\ReactUrl;
use App\Models\DocType;
use App\Models\Document;
use App\Models\PrintFormat;
use App\Notices\Notice;
use App\Printing\Exceptions\TemplateError;
use App\Printing\PrintRenderer;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Settings → Print formats: a company's own print templates (spec §4.6). Administrators only. */
final class PrintFormatsController
{
    public function index(): Response
    {
        return Inertia::render('Settings/PrintFormats/Index', [
            'formats' => PrintFormat::query()->with('docType')->orderBy('doc_type_id')->orderBy('name')->get()->map(fn (PrintFormat $f) => [
                'id' => $f->id,
                'docType' => $f->docType->displayLabel(),
                'name' => $f->name,
                'paper' => PrintFormat::PAPERS[$f->paper] ?? $f->paper,
                'isDefault' => (bool) $f->is_default,
                'url' => ReactUrl::to("settings/print-formats/{$f->id}/edit", absolute: false),
            ])->all(),
            'createUrl' => ReactUrl::to('settings/print-formats/create', absolute: false),
        ]);
    }

    public function create(): Response
    {
        return $this->form(null);
    }

    public function edit(string $subdomain, int $id): Response
    {
        return $this->form(PrintFormat::query()->findOrFail($id));
    }

    public function store(Request $request): RedirectResponse
    {
        $format = PrintFormat::query()->create($this->input($request, null));
        $format->keepOneDefault();
        Notice::success(__('Saved.'))->send();

        return redirect(ReactUrl::to("settings/print-formats/{$format->id}/edit", absolute: false));
    }

    public function update(Request $request, string $subdomain, int $id): RedirectResponse
    {
        $format = PrintFormat::query()->findOrFail($id);
        $format->update($this->input($request, $format));
        $format->keepOneDefault();
        Notice::success(__('Saved.'))->send();

        return back();
    }

    public function destroy(string $subdomain, int $id): RedirectResponse
    {
        PrintFormat::query()->findOrFail($id)->delete();
        Notice::success(__('Deleted.'))->send();

        return redirect(ReactUrl::to('settings/print-formats', absolute: false));
    }

    private function form(?PrintFormat $format): Response
    {
        $preview = null;
        if ($format) {
            $docType = $format->docType()->first();
            $latest = Document::for($docType)->newQuery()->latest('id')->value('id');
            $preview = $latest
                ? ['url' => route('zanix.print', ['subdomain' => tenant()->subdomain(), 'doctype' => $docType->name, 'id' => $latest, 'format' => $format->id]), 'missing' => null]
                : ['url' => null, 'missing' => __('Create a :doctype first, then preview this format with it.', ['doctype' => $docType->displayLabel()])];
        }

        return Inertia::render('Settings/PrintFormats/Form', [
            'format' => $format ? [
                'id' => $format->id,
                'doc_type_id' => (string) $format->doc_type_id,
                'name' => $format->name,
                'paper' => $format->paper,
                'orientation' => $format->orientation,
                'is_default' => (bool) $format->is_default,
                'template' => $format->template,
                'css' => $format->css ?? '',
            ] : null,
            'starter' => PrintFormat::starterTemplate(),
            'docTypes' => $this->docTypes()->map(fn (DocType $d) => ['value' => (string) $d->id, 'label' => $d->displayLabel()])->values()->all(),
            'papers' => collect(PrintFormat::PAPERS)->map(fn ($label, $value) => ['value' => $value, 'label' => __($label)])->values()->all(),
            'orientations' => [['value' => 'P', 'label' => __('Portrait')], ['value' => 'L', 'label' => __('Landscape')]],
            'preview' => $preview,
            'saveUrl' => ReactUrl::to($format ? "settings/print-formats/{$format->id}" : 'settings/print-formats', absolute: false),
            'listUrl' => ReactUrl::to('settings/print-formats', absolute: false),
        ]);
    }

    private function docTypes()
    {
        return DocType::query()->where('is_child', false)->orderBy('id')->get();
    }

    /** @return array<string, mixed> */
    private function input(Request $request, ?PrintFormat $format): array
    {
        $data = $request->validate([
            'doc_type_id' => ['required', 'integer', Rule::in($this->docTypes()->pluck('id')->all())],
            'name' => ['required', 'string', 'max:100', Rule::unique('print_formats', 'name')->where('doc_type_id', $request->integer('doc_type_id'))->ignore($format?->id)],
            'paper' => ['required', Rule::in(array_keys(PrintFormat::PAPERS))],
            'orientation' => ['required', Rule::in(['P', 'L'])],
            'is_default' => ['boolean'],
            'template' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail) use ($request) {
                try {
                    app(PrintRenderer::class)->validateTemplate((string) $value, $request->string('name')->toString() ?: __('new format'));
                } catch (TemplateError $e) {
                    $fail($e->getMessage());
                }
            }],
            'css' => ['nullable', 'string'],
        ], ['name.unique' => __('This document type already has a print format with this name. Choose another name.')],
            ['doc_type_id' => __('Document type'), 'name' => __('Name'), 'template' => __('Template')]);

        return $data + ['is_default' => false, 'css' => null];
    }
}
