<?php

namespace App\Selling\Controllers;

use App\Metadata\DocumentController;
use App\Models\Document;
use Illuminate\Validation\ValidationException;

/** Price lists (spec §6.3: e.g. wholesale and retail), each in one currency. */
class PriceListController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        if (empty($data['selling']) && empty($data['buying'])) {
            throw ValidationException::withMessages(['selling' => __('Tick "For Selling", "For Buying" or both.')]);
        }
    }
}
