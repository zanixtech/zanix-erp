<?php

namespace App\Accounting;

use App\Models\Company;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Each company types its own daily rate (spec §6.1; the Iraqi market rate
 * differs from the central bank's). Without a rate for the day, the latest
 * earlier rate is used and the user is reminded.
 */
class ExchangeRates
{
    /**
     * @return array{rate: string, date: string, stale: bool} rate as a decimal string; stale when an earlier day's rate is used
     */
    public function rate(int $companyId, int $fromCurrencyId, int $toCurrencyId, CarbonInterface|string $date, string $field = 'exchange_rate'): array
    {
        $date = Carbon::parse($date)->toDateString();

        if ($fromCurrencyId === $toCurrencyId) {
            return ['rate' => '1', 'date' => $date, 'stale' => false];
        }

        $row = DB::table('currency_exchanges')
            ->where('company_id', $companyId)->where('rate_date', '<=', $date)
            ->where(fn ($q) => $q->where(['from_currency_id' => $fromCurrencyId, 'to_currency_id' => $toCurrencyId])
                ->orWhere(fn ($q) => $q->where(['from_currency_id' => $toCurrencyId, 'to_currency_id' => $fromCurrencyId])))
            ->orderByDesc('rate_date')->orderByRaw('from_currency_id = ? desc', [$fromCurrencyId])
            ->first();

        if (! $row) {
            $codes = DB::table('currencies')->whereIn('id', [$fromCurrencyId, $toCurrencyId])->pluck('code', 'id');
            throw ValidationException::withMessages([$field => __('There is no exchange rate from :from to :to on or before :date. Enter the day\'s rate under Accounting → Currency Exchange.', [
                'from' => $codes[$fromCurrencyId] ?? '?', 'to' => $codes[$toCurrencyId] ?? '?', 'date' => $date,
            ])]);
        }

        $rate = (int) $row->from_currency_id === $fromCurrencyId
            ? rtrim(rtrim((string) $row->exchange_rate, '0'), '.')
            : bcdiv('1', (string) $row->exchange_rate, 9);

        return ['rate' => $rate, 'date' => Carbon::parse($row->rate_date)->toDateString(), 'stale' => Carbon::parse($row->rate_date)->toDateString() !== $date];
    }

    /** Converts an amount, exactly to 3 decimals (half up), never through floats. */
    public static function convert(string $amount, string $rate): string
    {
        $raw = bcmul($amount, $rate, 4);
        $sign = str_starts_with($raw, '-') ? '-' : '';

        return bcadd($raw, $sign.'0.0005', 3);
    }

    /**
     * Foreign currencies a company works with: accounts kept in them, or
     * rates entered in the last 30 days.
     *
     * @return list<int> currency ids
     */
    public function currenciesInUse(Company $company): array
    {
        $fromAccounts = DB::table('accounts')->where('company_id', $company->id)->whereNotNull('account_currency_id')->pluck('account_currency_id');
        $fromRates = DB::table('currency_exchanges')->where('company_id', $company->id)->where('rate_date', '>=', now()->subDays(30)->toDateString())
            ->get(['from_currency_id', 'to_currency_id'])->flatMap(fn ($r) => [$r->from_currency_id, $r->to_currency_id]);

        return $fromAccounts->merge($fromRates)->map(fn ($id) => (int) $id)->unique()
            ->reject(fn (int $id) => $id === $company->default_currency_id)->sort()->values()->all();
    }

    /**
     * Today's missing rates (spec §6.1: yesterday's rate is used and a reminder
     * is shown), each with the rate used instead, if any.
     *
     * @return list<array{currency_id: int, rate: ?string, date: ?string}>
     */
    public function missingToday(Company $company): array
    {
        $missing = [];
        foreach ($this->currenciesInUse($company) as $currencyId) {
            try {
                $found = $this->rate($company->id, $currencyId, $company->default_currency_id, now());
            } catch (ValidationException) {
                $missing[] = ['currency_id' => $currencyId, 'rate' => null, 'date' => null];

                continue;
            }
            if ($found['stale']) {
                $missing[] = ['currency_id' => $currencyId, 'rate' => $found['rate'], 'date' => $found['date']];
            }
        }

        return $missing;
    }
}
