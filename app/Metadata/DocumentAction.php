<?php

namespace App\Metadata;

use App\Forms\Input;
use App\Models\Document;
use App\Models\User;
use Closure;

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
     * @param  list<Input>|Closure(Document): list<Input>  $form
     * @param  bool  $primary  the page's main next step (e.g. "Add Payment" on an invoice still owed), shown filled
     * @param  bool  $navigate  the URL the handler returns is a page of Zanix to go to (e.g. an item's variants), not a file to offer
     * @param  bool  $hidden  run from somewhere else than its own button (e.g. "Disable" in an item's delete question)
     */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly string $icon,
        public readonly Closure $visible,
        public readonly Closure $handler,
        public readonly string $success = '',
        public readonly array|Closure $form = [],
        public readonly bool $primary = false,
        public readonly bool $navigate = false,
        public readonly bool $hidden = false,
    ) {}
}
