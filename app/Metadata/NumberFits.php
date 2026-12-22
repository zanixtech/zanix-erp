<?php

namespace App\Metadata;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A number small enough for its column: decimal(21, 3) holds 18 digits before
 * the point, decimal(21, 9) holds 12. Counted on the digits, because Laravel's
 * max: compares floats, which can't tell 10^18 from 10^18 - 1.
 */
final class NumberFits implements ValidationRule
{
    public function __construct(private readonly int $digits) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return; // "numeric" speaks for it
        }
        $whole = ltrim(explode('.', ltrim(is_float($value) ? sprintf('%.0F', abs($value)) : (string) $value, " +-\t"))[0], '0');
        if (strlen($whole) > $this->digits) {
            $fail(__(':attribute is too large: at most :digits digits before the decimal point. Check it for extra zeros.', ['digits' => $this->digits]));
        }
    }
}
