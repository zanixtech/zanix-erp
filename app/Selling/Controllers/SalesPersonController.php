<?php

namespace App\Selling\Controllers;

use App\Metadata\DocumentController;
use App\Models\Document;
use App\Support\Decimal;
use Illuminate\Validation\ValidationException;

/** A salesperson and their commission rate (spec §6.3). */
class SalesPersonController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        if (filled($data['commission_rate'] ?? null) && (! Decimal::is($data['commission_rate']) || bccomp((string) $data['commission_rate'], '0', 9) < 0 || bccomp((string) $data['commission_rate'], '100', 9) > 0)) {
            throw ValidationException::withMessages(['commission_rate' => __('The commission is a percentage from 0 to 100.')]);
        }
    }
}
