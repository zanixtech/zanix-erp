<?php

namespace App\Http\Middleware;

use App\Support\Digits;
use Illuminate\Foundation\Http\Middleware\TransformsRequest;

/**
 * Server-side half of digit normalisation (spec §4.4): query strings, form
 * fields and JSON bodies (screens and API) all reach the app with 0-9.
 */
class NormalizeDigits extends TransformsRequest
{
    protected function transform($key, $value)
    {
        return Digits::normalize($value);
    }
}
