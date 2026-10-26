<?php

namespace App\Metadata;

/**
 * The doc types modules declare in code. Modules register their definitions
 * from a service provider; {@see MetadataSync} writes them into each tenant.
 */
class DocTypeRegistry
{
    /** @var array<string, \Closure(): DocTypeDefinition> */
    private array $definitions = [];

    /** @param \Closure(): DocTypeDefinition $definition */
    public function register(string $name, \Closure $definition): void
    {
        $this->definitions[$name] = $definition;
    }

    /** @return array<string, DocTypeDefinition> */
    public function all(): array
    {
        return array_map(fn (\Closure $make) => $make(), $this->definitions);
    }
}
