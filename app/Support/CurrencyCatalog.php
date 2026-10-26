<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use NumberFormatter;
use ResourceBundle;

/**
 * The world's currencies in use today (ISO 4217), from the ICU data that
 * ships with PHP's intl extension: code, English name, symbol and the
 * decimals normally shown (IQD 0, USD 2; spec §6.1).
 */
final class CurrencyCatalog
{
    /** Enabled in every new tenant (spec §1: IQD and USD are central). */
    public const ENABLED_BY_DEFAULT = ['IQD', 'USD'];

    /** @return array<string, array{code: string, currency_name: string, symbol: string, fraction_digits: int}> */
    public static function all(): array
    {
        $names = ResourceBundle::create('en', 'ICUDATA-curr')->get('Currencies');
        $currencies = [];

        foreach (self::activeCodes() as $code) {
            $entry = $names->get($code);
            $formatter = new NumberFormatter("en@currency={$code}", NumberFormatter::CURRENCY);

            $currencies[$code] = [
                'code' => $code,
                'currency_name' => $entry ? $entry->get(1) : $code,
                'symbol' => $entry ? $entry->get(0) : $code,
                'fraction_digits' => (int) $formatter->getAttribute(NumberFormatter::FRACTION_DIGITS),
            ];
        }

        return $currencies;
    }

    /** @return list<string> */
    public static function activeCodes(): array
    {
        $map = ResourceBundle::create('supplementalData', 'ICUDATA-curr', false)->get('CurrencyMap');
        $codes = [];

        foreach ($map as $periods) {
            foreach ($periods as $period) {
                $p = iterator_to_array($period);
                // In use today, legal tender, and not a fund, metal or test code (X..).
                if (! isset($p['to']) && ($p['tender'] ?? 'true') !== 'false' && $p['id'][0] !== 'X') {
                    $codes[$p['id']] = true;
                }
            }
        }

        ksort($codes);

        return array_keys($codes);
    }

    /** Adds missing currencies to the current tenant. Existing rows (and what the customer changed) are kept. */
    public static function install(): void
    {
        $now = now();
        $rows = array_map(fn (array $c) => $c + [
            'is_enabled' => in_array($c['code'], self::ENABLED_BY_DEFAULT, true),
            'created_at' => $now,
            'updated_at' => $now,
        ], array_values(self::all()));

        DB::table('currencies')->insertOrIgnore($rows);
    }
}
