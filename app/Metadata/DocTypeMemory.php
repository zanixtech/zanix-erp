<?php

namespace App\Metadata;

use App\Models\DocType;
use Illuminate\Support\Collection;

/**
 * The company's document types by name, read once per request or queued job (bound as scoped): one page looks
 * the same few up dozens of times, for permissions, links and defaults. Each answer is a copy, without the
 * fields: DocType::named() reads those. A change to a document type forgets them (MetadataServiceProvider).
 */
final class DocTypeMemory
{
    /** @var array<string, Collection<string, DocType>> database => name => doc type (a command may go through many companies) */
    private array $known = [];

    public function get(string $name): ?DocType
    {
        $database = (string) (new DocType)->getConnection()->getDatabaseName();
        $found = ($this->known[$database] ??= DocType::query()->get()->keyBy('name'))->get($name);

        return $found ? clone $found : null;
    }

    public function forget(): void
    {
        $this->known = [];
    }
}
