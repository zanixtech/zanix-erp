<?php

namespace App\Http\Controllers\Next\Owner;

use App\Enums\OwnerRole;
use App\Frontend\Paged;
use App\Frontend\ReactUrl;
use App\I18n\TranslationEditor;
use App\Models\Language;
use App\Models\Translation;
use App\Models\TranslationKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Owner portal → Translations (spec §4.3): people write Kurdish and Arabic for
 * every string of the product, shared by all customers. Never
 * machine-translated (spec §2). For the owner and support.
 */
final class TranslationsController
{
    private const PAGE_SIZES = [25, 50, 100];

    private const STATUSES = ['missing', 'outdated', 'done', 'all'];

    private const PARTS = ['zanix', 'laravel', 'filament', 'all'];

    public function __construct(private readonly TranslationEditor $editor) {}

    public function index(Request $request): Response
    {
        $this->allow();
        $locale = $this->locale((string) $request->query('locale', ''));
        $status = in_array($request->query('status'), self::STATUSES, true) ? (string) $request->query('status') : 'missing';
        $part = in_array($request->query('part'), self::PARTS, true) ? (string) $request->query('part') : 'all';
        $search = trim($request->string('search')->toString());
        $perPage = in_array((int) $request->query('per_page'), self::PAGE_SIZES, true) ? (int) $request->query('per_page') : self::PAGE_SIZES[0];

        $page = $this->rows($locale)
            ->when($search !== '', fn (Builder $q) => $q->where('translation_keys.source', 'ilike', '%'.addcslashes($search, '%_\\').'%'))
            ->when($status === 'missing', fn (Builder $q) => $q->whereNull('translations.id'))
            ->when($status === 'outdated', fn (Builder $q) => $q->whereNotNull('translations.id')->whereColumn('translations.source_hash', '!=', 'translation_keys.source_hash'))
            ->when($status === 'done', fn (Builder $q) => $q->whereNotNull('translations.id')->whereColumn('translations.source_hash', 'translation_keys.source_hash'))
            ->when($part === 'zanix', fn (Builder $q) => $q->where('translation_keys.namespace', '')->where('translation_keys.group', '*'))
            ->when($part === 'laravel', fn (Builder $q) => $q->where('translation_keys.namespace', '')->where('translation_keys.group', '!=', '*'))
            ->when($part === 'filament', fn (Builder $q) => $q->where('translation_keys.namespace', 'like', 'filament%'))
            ->orderBy('translation_keys.id')
            ->paginate($perPage)->withQueryString();

        $languages = Language::query()->where('code', '!=', 'en')->orderBy('sort')->get();

        return Inertia::render('Owner/Translations', [
            'locale' => $locale,
            'languages' => $languages->map(fn (Language $l) => ['value' => $l->code, 'label' => $l->native_name])->values()->all(),
            'languageName' => $languages->firstWhere('code', $locale)?->native_name ?? $locale,
            'dir' => Language::directionOf($locale),
            'coverage' => $this->coverage($locale),
            'filters' => ['status' => $status, 'part' => $part, 'search' => $search, 'perPage' => $perPage],
            'pageSizes' => self::PAGE_SIZES,
            'statusOptions' => [
                ['value' => 'missing', 'label' => __('Missing')],
                ['value' => 'outdated', 'label' => __('Out of date')],
                ['value' => 'done', 'label' => __('Translated')],
                ['value' => 'all', 'label' => __('All')],
            ],
            'partOptions' => [
                ['value' => 'all', 'label' => __('All')],
                ['value' => 'zanix', 'label' => 'Zanix ERP'],
                ['value' => 'laravel', 'label' => __('Validation and system messages')],
                ['value' => 'filament', 'label' => __('Screens (Filament)')],
            ],
            'statusLabels' => $this->statusLabels(),
            'strings' => Paged::of($page, fn (TranslationKey $k) => $this->row($k)),
            'url' => ReactUrl::to(config('zanix.owner_path').'/translations', absolute: false),
        ]);
    }

    /**
     * One translation, saved as the person leaves the box. Answers with the
     * row's new status and the coverage line, so the list stays as it is.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $this->allow();
        $data = $request->validate([
            'locale' => ['required', 'string'],
            'value' => ['nullable', 'string'],
        ], [], ['value' => __('Translation'), 'locale' => __('Language')]);

        $key = TranslationKey::query()->whereNotNull('last_seen_at')->find($id)
            ?? abort(404, __('This string is no longer in the product. Open the translation list again.'));

        // Throws a ValidationException (e.g. a placeholder left out): a 422 with the reason, shown at the row.
        $this->editor->save($key, $data['locale'], $data['value'] ?? null, $request->user('owner'));

        $row = $this->rows($data['locale'])->where('translation_keys.id', $key->id)->sole();

        return response()->json([...$this->row($row), 'coverage' => $this->coverage($data['locale'])]);
    }

    /** Strings still in the product, with their translation in the language (if any). */
    private function rows(string $locale): Builder
    {
        return TranslationKey::query()
            ->whereNotNull('last_seen_at')
            ->leftJoin('translations', fn ($join) => $join->on('translations.translation_key_id', '=', 'translation_keys.id')->where('translations.locale', $locale))
            ->select('translation_keys.*', 'translations.value as translated_value', 'translations.origin as translated_origin',
                DB::raw('(translations.id is not null and translations.source_hash <> translation_keys.source_hash) as is_outdated'));
    }

    /** @return array{id: int, source: string, description: ?string, value: string, status: string} */
    private function row(TranslationKey $k): array
    {
        $description = ($k->namespace ? "{$k->namespace}::" : '').($k->group === '*' ? '' : "{$k->group}.{$k->key}");

        return [
            'id' => $k->id,
            'source' => $k->source,
            'description' => $description !== '' ? $description : null,
            'value' => (string) $k->translated_value,
            'status' => match (true) {
                $k->translated_value === null => 'missing',
                (bool) $k->is_outdated => 'outdated',
                $k->translated_origin === Translation::FILE => 'file',
                default => 'done',
            },
        ];
    }

    /** @return array<string, string> */
    private function statusLabels(): array
    {
        return ['missing' => __('Missing'), 'outdated' => __('Out of date'), 'file' => __('From Filament/Laravel'), 'done' => __('Done')];
    }

    private function coverage(string $locale): string
    {
        return __(':percent% done: :translated of :total strings translated, :outdated out of date (the English changed since).', $this->editor->coverage($locale));
    }

    /** English is the source; an unknown language opens the first one, as the Filament page did. */
    private function locale(string $asked): string
    {
        if ($asked !== '' && $asked !== 'en' && Language::query()->whereKey($asked)->exists()) {
            return $asked;
        }

        return Language::query()->where('code', '!=', 'en')->orderBy('sort')->value('code') ?? 'ckb';
    }

    private function allow(): void
    {
        abort_unless(in_array(OwnerRole::current(), [OwnerRole::Owner, OwnerRole::Support], true), 403,
            __('Only the owner and support staff can edit translations. Ask the owner if a string needs translating.'));
    }
}
