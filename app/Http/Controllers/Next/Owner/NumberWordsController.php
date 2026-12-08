<?php

namespace App\Http\Controllers\Next\Owner;

use App\Enums\OwnerRole;
use App\Frontend\ReactUrl;
use App\I18n\NumberWordsRulesForm;
use App\Models\Language;
use App\Notices\Notice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Owner portal → Amounts in words (spec §4.6): people write how each
 * language says amounts, for "total in words" on prints. Owner and support.
 */
final class NumberWordsController
{
    public function __construct(private readonly NumberWordsRulesForm $form) {}

    public function index(Request $request): Response
    {
        $this->allow();
        $languages = Language::query()->orderBy('sort')->orderBy('name')->get();
        $asked = $request->string('locale')->toString();
        $language = $languages->firstWhere('code', $asked)
            ?? $languages->firstWhere('code', 'ckb')
            ?? $languages->first();
        abort_if($language === null, 404, __('There are no languages yet. Add a language under Translations first, then write its number words.'));

        $values = $this->form->load($language->code);

        return Inertia::render('Owner/NumberWords', [
            'locale' => $language->code,
            'dir' => $language->direction === 'rtl' ? 'rtl' : 'ltr',
            'languages' => $languages->map(fn (Language $l) => ['value' => $l->code, 'label' => (string) $l->native_name])->values()->all(),
            'values' => $values,
            'preview' => $this->form->preview($values),
            'currencies' => $this->form->currencyCodes(array_column($values['currencies'], 'code')),
            'pageUrl' => $this->url(),
            'previewUrl' => $this->url('preview'),
            'saveUrl' => $this->url($language->code),
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        $this->allow();

        return response()->json(['preview' => $this->form->preview($request->all())]);
    }

    public function update(Request $request, string $locale): RedirectResponse
    {
        $this->allow();
        abort_unless(Language::query()->whereKey($locale)->exists(), 404, __('There is no language ":locale". Choose a language from the list.', ['locale' => $locale]));

        $this->form->save($locale, $request->all(), auth('owner')->id());
        Notice::success(__('Saved. Prints in this language now show amounts in words.'))->send();

        return redirect($this->url('', ['locale' => $locale]));
    }

    private function allow(): void
    {
        abort_unless(in_array(OwnerRole::current(), [OwnerRole::Owner, OwnerRole::Support], true), 403,
            __('Only the owner and support staff can write amounts in words. Ask the owner if you need to change them.'));
    }

    /** @param array<string, string> $query */
    private function url(string $rest = '', array $query = []): string
    {
        return ReactUrl::to(rtrim(config('zanix.owner_path').'/number-words/'.$rest, '/'), $query, absolute: false);
    }
}
