<?php

namespace App\Metadata;

use App\Models\User;
use Closure;

/**
 * A button over one of a form's tables that works on what is typed, before it
 * is saved: e.g. "Auto allocate" on a payment's invoices. The handler gets the
 * form's values and returns the values to put on the form (nothing is saved),
 * or throws a ValidationException to say why it can't.
 */
final class FormAction
{
    /**
     * @param  Closure(array<string, mixed>, User): array{values: array<string, mixed>, message?: ?string}  $handler
     */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly Closure $handler,
    ) {}
}
