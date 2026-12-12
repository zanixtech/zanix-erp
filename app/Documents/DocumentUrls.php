<?php

namespace App\Documents;

/**
 * Where a document opens (spec §4.2: the generic document page, /d/{doctype}/{id}),
 * for links from reports, summaries and notifications. One place, so the
 * address can follow the screen when documents move to React (spec §3).
 */
final class DocumentUrls
{
    public static function edit(string $docType, int|string $id): string
    {
        $path = "d/{$docType}/{$id}";

        return tenancy()->initialized ? tenant()->url($path) : url($path);
    }

    /** @param  array<string, mixed>  $values  fields filled in on the new document */
    public static function create(string $docType, array $values = []): string
    {
        $path = "d/{$docType}/new".($values ? '?'.http_build_query($values) : '');

        return tenancy()->initialized ? tenant()->url($path) : url($path);
    }

    public static function list(string $docType): string
    {
        return tenancy()->initialized ? tenant()->url("d/{$docType}") : url("d/{$docType}");
    }
}
