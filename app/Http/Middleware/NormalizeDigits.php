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
    /** Another system's password or key (a customer's private details) is kept exactly as typed; bootstrap/app.php keeps its spaces too. */
    public const AS_TYPED = 'secret_as_typed';

    protected function transform($key, $value)
    {
        return $key === self::AS_TYPED ? $value : Digits::normalize($value);
    }
}
