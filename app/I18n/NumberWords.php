<?php

namespace App\I18n;

use App\Models\Currency;
use App\Models\NumberWordRules;

/**
 * Says an amount in words in a language (spec §4.6), from that language's
 * rules (written by people, never machine-translated). Supports languages
 * that put ones before tens (Arabic), that join with "and" (Kurdish,
 * Arabic) and that have special forms for 1, 2, 3–10 and 11+ (Arabic).
 *
 *   spell('2500000', 'en', IQD) → "two million five hundred thousand Iraqi dinars only"
 */
class NumberWords
{
    private const SCALES = ['billion' => 1_000_000_000, 'million' => 1_000_000, 'thousand' => 1_000];

    /** @var array<string, array|null> */
    private array $rules = [];

    /** Null when the language has no rules yet (the print simply leaves it out). */
    public function spell(string $amount, string $locale, ?Currency $currency = null): ?string
    {
        $rules = $this->rulesFor($locale);
        if (! $rules) {
            return null;
        }

        [$major, $minor] = $this->split($amount, $currency?->fraction_digits ?? 0);
        $currencyRules = $currency ? ($rules['currencies'][$currency->code] ?? null) : null;

        $text = $currencyRules
            ? $this->counted($major, $currencyRules['major'], $rules)
            : $this->number($major, $rules);

        if ($minor > 0 && $currencyRules) {
            $text = $this->fill($rules['minor_template'] ?? ':major :minor', [
                'major' => $text,
                'minor' => $this->counted($minor, $currencyRules['minor'], $rules),
            ]);
        }

        if ($currency && ! $currencyRules) {
            $text .= ' '.$currency->code; // no wording for this currency yet: the code still makes it clear
        }

        return trim($this->fill($rules['amount_template'] ?? ':amount', ['amount' => $text]));
    }

    /** Sample sentences for the editor's preview. @return array<string, string|null> */
    public function preview(array $rules): array
    {
        $samples = ['1', '2', '11', '21', '105', '1000', '2000', '15000', '2500000', '1001001'];
        $out = [];
        foreach ($samples as $n) {
            $out[$n] = $this->number((int) $n, $rules);
        }

        return $out;
    }

    /** A whole number in words, 0 to 999,999,999,999. */
    public function number(int $n, array $rules): string
    {
        if ($n === 0) {
            return $rules['ones'][0] ?? '0';
        }

        $parts = [];
        foreach (self::SCALES as $scale => $value) {
            $count = intdiv($n, $value);
            $n %= $value;
            if ($count > 0) {
                $parts[] = $this->counted($count, $rules['scales'][$scale] ?? [], $rules);
            }
        }

        if ($n > 0) {
            $parts[] = $this->belowThousand($n, $rules);
        }

        return implode($rules['scale_joiner'] ?? ' ', $parts);
    }

    /**
     * A count of something with its grammatical forms: exactly 1 ("one"),
     * exactly 2 ("two", e.g. Arabic dual), 3–10 ("few", e.g. Arabic plural)
     * and the rest ("many"). Empty forms fall back to "<number> <many>".
     *
     * @param  array{one?: string, two?: string, few?: string, many?: string}  $forms
     */
    private function counted(int $count, array $forms, array $rules): string
    {
        return match (true) {
            $count === 1 && filled($forms['one'] ?? null) => $forms['one'],
            $count === 2 && filled($forms['two'] ?? null) => $forms['two'],
            $count >= 3 && $count <= 10 && filled($forms['few'] ?? null) => $this->number($count, $rules).' '.$forms['few'],
            default => trim($this->number($count, $rules).' '.($forms['many'] ?? '')),
        };
    }

    private function belowThousand(int $n, array $rules): string
    {
        $hundreds = intdiv($n, 100);
        $rest = $n % 100;
        $parts = [];

        if ($hundreds > 0) {
            $parts[] = $rules['hundreds'][$hundreds - 1] ?? '';
        }

        if ($rest > 0) {
            if ($rest < 20) {
                $parts[] = $rules['ones'][$rest] ?? (string) $rest;
            } else {
                $tens = $rules['tens'][intdiv($rest, 10) - 2] ?? '';
                $ones = $rest % 10;
                $parts[] = $ones === 0 ? $tens : (($rules['tens_first'] ?? true)
                    ? $tens.($rules['tens_joiner'] ?? ' ').($rules['ones'][$ones] ?? '')
                    : ($rules['ones'][$ones] ?? '').($rules['tens_joiner'] ?? ' ').$tens);
            }
        }

        return implode($rules['hundreds_joiner'] ?? ' ', array_filter($parts, 'strlen'));
    }

    /** @return array{0: int, 1: int} whole units and minor units (rounded half up on the string) */
    private function split(string $amount, int $digits): array
    {
        $amount = ltrim(trim($amount), '+');
        [$int, $frac] = array_pad(explode('.', ltrim($amount, '-'), 2), 2, '');
        if ($digits === 0) {
            return [(int) $int + ((int) ($frac[0] ?? 0) >= 5 ? 1 : 0), 0];
        }

        $frac = str_pad($frac, $digits + 1, '0');
        $minor = (int) substr($frac, 0, $digits) + ((int) $frac[$digits] >= 5 ? 1 : 0);
        $int = (int) $int;
        if ($minor >= 10 ** $digits) {
            $int++;
            $minor -= 10 ** $digits;
        }

        return [$int, $minor];
    }

    private function fill(string $template, array $values): string
    {
        foreach ($values as $key => $value) {
            $template = str_replace(':'.$key, $value, $template);
        }

        return $template;
    }

    private function rulesFor(string $locale): ?array
    {
        if (! array_key_exists($locale, $this->rules)) {
            $this->rules[$locale] = NumberWordRules::query()->find($locale)?->rules;
        }

        return $this->rules[$locale];
    }
}
