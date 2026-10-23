<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Reference code shown to the user for unexpected errors and written to the
 * log with the full details, so support can find the entry (spec §4.10).
 * One code per request.
 */
final class ErrorReference
{
    private static ?string $current = null;

    public static function current(): string
    {
        return self::$current ??= 'ZX-'.Str::upper(Str::random(8));
    }

    public static function reset(): void
    {
        self::$current = null;
    }
}
