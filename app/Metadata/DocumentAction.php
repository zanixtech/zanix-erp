<?php

namespace App\Metadata;

use App\Models\Document;
use App\Models\User;
use Closure;

/**
 * A button a doc type adds to its document page, e.g. "Receive" on a stock
 * transfer sent through transit. The handler runs the step (usually through
 * DocumentService) and may return a document to open next.
 */
final class DocumentAction
{
    /**
     * @param  Closure(Document, User): bool  $visible
     * @param  Closure(Document, User): ?Document  $handler
     */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly string $icon,
        public readonly Closure $visible,
        public readonly Closure $handler,
        public readonly string $success = '',
    ) {}
}
