<?php

namespace App\Filament\App\Pages\Documents;

use Illuminate\Database\Eloquent\Model;

/**
 * The generic document pages (list, new, edit) moved to the React screens at
 * the end of phase 3 (spec §3). Their routes redirect there (see
 * InteractsWithDocType::routes) and the classes stay until Filament is
 * removed (phase 6).
 */
trait OpensOnReactScreens
{
    /**
     * Documents open on the React screens now (spec §3): this page's address
     * there, with any other parameters as the query. Every getUrl() caller
     * (sidebar, desktop, widgets, links) follows without changes.
     */
    public static function getUrl(array $parameters = [], bool $isAbsolute = true, ?string $panel = null, ?Model $tenant = null, bool $shouldGuessMissingParameters = false, ?string $configuration = null): string
    {
        $path = preg_replace_callback('/\{(\w+)\}/', function (array $m) use (&$parameters) {
            $value = $parameters[$m[1]] ?? '';
            unset($parameters[$m[1]]);

            return (string) $value;
        }, 'next/'.static::$slug);
        $path .= $parameters ? '?'.http_build_query($parameters) : '';

        if (! $isAbsolute) {
            return '/'.$path;
        }

        return tenancy()->initialized ? tenant()->url($path) : url($path);
    }
}
