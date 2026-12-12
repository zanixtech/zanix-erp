<?php

namespace App\I18n;

use App\Models\NumberWordRules;
use App\Support\CurrencyCatalog;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The owner portal's "Amounts in words" form (spec §4.6): one language's
 * number words as the form shows them, the live preview from unsaved
 * values, and saving them. People write the words; never machine-translated.
 *
 * Joining words keep their spaces exactly as typed (" و ", " and ").
 */
final class NumberWordsRulesForm
{
    public const SCALES = ['thousand', 'million', 'billion'];

    public const FORMS = ['one', 'two', 'few', 'many'];

    public function __construct(private readonly NumberWords $words) {}

    /** The form's values for a language: its saved rules, or empty words with the usual defaults. @return array<string, mixed> */
    public function load(string $locale): array
    {
        $rules = NumberWordRules::query()->find($locale)?->rules ?? [];

        return [
            'ones' => $this->strings($rules['ones'] ?? [], 20),
            'tens' => $this->strings($rules['tens'] ?? [], 8),
            'hundreds' => $this->strings($rules['hundreds'] ?? [], 9),
            'tens_first' => (bool) ($rules['tens_first'] ?? true),
            'tens_joiner' => (string) ($rules['tens_joiner'] ?? ' '),
            'hundreds_joiner' => (string) ($rules['hundreds_joiner'] ?? ' '),
            'scale_joiner' => (string) ($rules['scale_joiner'] ?? ' '),
            'scales' => $this->scales($rules['scales'] ?? []),
            'amount_template' => (string) ($rules['amount_template'] ?? ':amount'),
            'minor_template' => (string) ($rules['minor_template'] ?? ':major :minor'),
            'currencies' => collect($rules['currencies'] ?? [])
                ->map(fn ($c, $code) => ['code' => (string) $code, 'major' => $this->forms($c['major'] ?? []), 'minor' => $this->forms($c['minor'] ?? [])])
                ->values()->all(),
        ];
    }

    /**
     * Sample numbers in words from unsaved values, for the preview.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{number: string, words: string|null}>
     */
    public function preview(array $data): array
    {
        return collect($this->words->preview($this->numberRules($data)))
            ->map(fn ($words, $n) => ['number' => number_format((int) $n), 'words' => filled($words) ? (string) $words : null])
            ->values()->all();
    }

    /**
     * Checks and saves a language's rules, as typed.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function save(string $locale, array $data, ?int $updatedBy): NumberWordRules
    {
        $this->validate($data);

        return NumberWordRules::query()->updateOrCreate(['locale' => $locale], [
            'rules' => $this->numberRules($data) + [
                'amount_template' => (string) $data['amount_template'],
                'minor_template' => (string) $data['minor_template'],
                'currencies' => collect($data['currencies'] ?? [])
                    ->mapWithKeys(fn ($c) => [(string) $c['code'] => ['major' => $this->forms($c['major'] ?? []), 'minor' => $this->forms($c['minor'] ?? [])]])
                    ->all(),
            ],
            'updated_by' => $updatedBy,
        ]);
    }

    /** Currencies a language can name: every currency in use today (each customer has the same list), plus any already named. @return list<string> */
    public function currencyCodes(array $named = []): array
    {
        $codes = array_unique(array_merge(CurrencyCatalog::activeCodes(), array_map('strval', $named)));
        sort($codes);

        return array_values($codes);
    }

    /** @param array<string, mixed> $data */
    private function validate(array $data): void
    {
        $rules = [
            'tens_first' => ['boolean'],
            'tens_joiner' => ['nullable', 'string', 'max:50'],
            'hundreds_joiner' => ['nullable', 'string', 'max:50'],
            'scale_joiner' => ['nullable', 'string', 'max:50'],
            'scales' => ['nullable', 'array'],
            'scales.*.*' => ['nullable', 'string', 'max:255'],
            'amount_template' => ['required', 'string', 'max:255'],
            'minor_template' => ['required', 'string', 'max:255'],
            'currencies' => ['nullable', 'array'],
            'currencies.*.code' => ['required', 'string', Rule::in($this->currencyCodes()), 'distinct'],
            'currencies.*.major.*' => ['nullable', 'string', 'max:255'],
            'currencies.*.minor.*' => ['nullable', 'string', 'max:255'],
        ];
        $messages = [
            'amount_template.required' => __('Write the whole sentence, with :amount where the amount and its currency go. For example ":amount only".'),
            'minor_template.required' => __('Write how an amount with fils or cents is said, with :major and :minor. For example ":major and :minor".'),
            'currencies.*.code.required' => __('Choose the currency of each row of currency names, or remove the row.'),
            'currencies.*.code.in' => __('":code" is not a currency code. Choose one from the list.', ['code' => ':input']),
            'currencies.*.code.distinct' => __(':code is named twice. Keep one row for it and remove the other.', ['code' => ':input']),
        ];
        foreach (['ones' => [range(0, 19), 1], 'tens' => [range(2, 9), 10], 'hundreds' => [range(1, 9), 100]] as $group => [$numbers, $step]) {
            foreach ($numbers as $i => $n) {
                $rules["{$group}.{$i}"] = ['required', 'string', 'max:255'];
                $messages["{$group}.{$i}.required"] = __('Write :number in words. Every number from 0 to 19, every ten and every hundred is needed.', ['number' => $n * $step]);
            }
        }

        Validator::make($data, $rules, $messages, [
            'tens_joiner' => __('Between tens and ones'),
            'hundreds_joiner' => __('After hundreds'),
            'scale_joiner' => __('Between thousands, millions …'),
            'amount_template' => __('Whole sentence'),
            'minor_template' => __('With fils or cents'),
        ])->validate();
    }

    /** The rules that say numbers (all but the amount sentences and currencies). @param array<string, mixed> $data @return array<string, mixed> */
    private function numberRules(array $data): array
    {
        return [
            'ones' => $this->strings($data['ones'] ?? [], 20),
            'tens' => $this->strings($data['tens'] ?? [], 8),
            'hundreds' => $this->strings($data['hundreds'] ?? [], 9),
            'tens_first' => filter_var($data['tens_first'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'tens_joiner' => $this->string($data['tens_joiner'] ?? ''),
            'hundreds_joiner' => $this->string($data['hundreds_joiner'] ?? ''),
            'scale_joiner' => $this->string($data['scale_joiner'] ?? ''),
            'scales' => $this->scales(is_array($data['scales'] ?? null) ? $data['scales'] : []),
        ];
    }

    /** @return array<string, array<string, string>> */
    private function scales(array $scales): array
    {
        return collect(self::SCALES)->mapWithKeys(fn (string $s) => [$s => $this->forms(is_array($scales[$s] ?? null) ? $scales[$s] : [])])->all();
    }

    /** @return array{one: string, two: string, few: string, many: string} */
    private function forms(mixed $forms): array
    {
        $forms = is_array($forms) ? $forms : [];

        return collect(self::FORMS)->mapWithKeys(fn (string $f) => [$f => $this->string($forms[$f] ?? '')])->all();
    }

    /** Exactly $count strings, in order. @return list<string> */
    private function strings(mixed $values, int $count): array
    {
        $values = is_array($values) ? array_values($values) : [];

        return array_map(fn (int $i) => $this->string($values[$i] ?? ''), range(0, $count - 1));
    }

    private function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
