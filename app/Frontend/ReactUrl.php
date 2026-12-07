<?php

namespace App\Frontend;

/** An address on the React screens (spec §3): /next/{path}, in the current company system when there is one. */
final class ReactUrl
{
    /** @param  array<string, mixed>  $query */
    public static function to(string $path, array $query = [], bool $absolute = true): string
    {
        $path = rtrim('next/'.ltrim($path, '/'), '/');
        $path .= $query ? '?'.http_build_query($query) : '';

        if (! $absolute) {
            return '/'.$path;
        }

        return tenancy()->initialized ? tenant()->url($path) : url($path);
    }
}
