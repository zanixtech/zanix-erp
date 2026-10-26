<?php

namespace App\Metadata;

use App\Models\Document;
use App\Models\User;
use Closure;
use Filament\Schemas\Components\Component;

/**
 * A button a doc type adds to its document page, e.g. "Receive" on a stock
 * transfer sent through transit. It can ask a few questions first ($form).
 * The handler runs the step (usually through DocumentService) and may return
 * a document to open next, or a URL to open in a new tab (e.g. a PDF).
 */
final class DocumentAction
{
    /**
     * @param  Closure(Document, User): bool  $visible
     * @param  Closure(Document, User, array<string, mixed>): (Document|string|null)  $handler
     * @param  list<Component>|Closure(Document): list<Component>  $form
     */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly string $icon,
        public readonly Closure $visible,
        public readonly Closure $handler,
        public readonly string $success = '',
        public readonly array|Closure $form = [],
    ) {}
}
