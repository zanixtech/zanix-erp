<?php

namespace App\Metadata;

use App\Models\User;
use Closure;

/**
 * A button over one of a form's tables that works on what is typed, before it
 * is saved: e.g. "Auto allocate" on a payment's invoices. The handler gets the
 * form's values and returns the values to put on the form (nothing is saved),
 * or throws a ValidationException to say why it can't. With $onChange it isn't a
 * button: it runs when that field changes, and the table's rows are only what it
 * answers (a variant's attributes, from its template).
 */
final class FormAction
{
    /**
     * @param  Closure(array<string, mixed>, User): array{values: array<string, mixed>, message?: ?string}  $handler
     * @param  ?string  $onChange  the field whose change runs it
     * @param  list<string>  $fixed  row fields it fills that aren't typed over
     */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly Closure $handler,
        public readonly ?string $onChange = null,
        public readonly array $fixed = [],
    ) {}
}
