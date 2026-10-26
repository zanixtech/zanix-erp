<?php

namespace App\Http\Middleware;

use App\Support\Digits;
use Illuminate\Foundation\Http\Middleware\TransformsRequest;

/**
 * Server-side half of digit normalisation (spec §4.4): query strings, form
 * fields, JSON bodies (API) and Livewire updates all reach the app with 0-9.
 */
class NormalizeDigits extends TransformsRequest
{
    protected function transform($key, $value)
    {
        // A Livewire snapshot is signed with a checksum; changing it would
        // invalidate the request. Its data was normalised when it was set.
        if (is_string($key) && preg_match('/^components\.\d+\.snapshot$/', $key)) {
            return $value;
        }

        return Digits::normalize($value);
    }
}
