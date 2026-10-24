<?php

namespace App\Accounting\Controllers;

use App\Metadata\DocumentController;
use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The company's own daily rate (spec §6.1). One rate per pair and day. */
class CurrencyExchangeController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        if ((int) $data['from_currency_id'] === (int) $data['to_currency_id']) {
            throw ValidationException::withMessages(['to_currency_id' => __('Choose two different currencies.')]);
        }
        if (bccomp((string) $data['exchange_rate'], '0', 9) <= 0) {
            throw ValidationException::withMessages(['exchange_rate' => __('The rate must be more than 0.')]);
        }

        $duplicate = DB::table('currency_exchanges')->where([
            'company_id' => $data['company_id'], 'rate_date' => $data['rate_date'],
            'from_currency_id' => $data['from_currency_id'], 'to_currency_id' => $data['to_currency_id'],
        ])->when($existing, fn ($q) => $q->where('id', '!=', $existing->getKey()))->exists();

        if ($duplicate) {
            throw ValidationException::withMessages(['rate_date' => __('A rate for this pair is already entered for :date. Open it and change it instead.', ['date' => $data['rate_date']])]);
        }
    }
}
