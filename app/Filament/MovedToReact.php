<?php

namespace App\Filament;

use App\Http\Controllers\Next\OldAddress;
use Filament\Pages\PageConfiguration;
use Filament\Panel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;

/**
 * A Filament page whose screen moved to React (spec §3). Its getUrl() returns
 * the React address, so every caller (sidebar, desktop, widgets, links)
 * follows without changes, and its old address redirects there. The class
 * stays until Filament is removed (phase 6), because older tests drive it.
 */
trait MovedToReact
{
    /** The page's place under /next, with {parameters}; the same as its Filament slug unless a page says otherwise. */
    protected static function reactPath(): string
    {
        return (string) static::$slug;
    }

    public static function getUrl(array $parameters = [], bool $isAbsolute = true, ?string $panel = null, ?Model $tenant = null, bool $shouldGuessMissingParameters = false, ?string $configuration = null): string
    {
        $path = preg_replace_callback('/\{(\w+)\}/', function (array $m) use (&$parameters) {
            $value = $parameters[$m[1]] ?? '';
            unset($parameters[$m[1]]);

            return (string) $value;
        }, rtrim('next/'.static::reactPath(), '/'));
        $path .= $parameters ? '?'.http_build_query($parameters) : '';

        if (! $isAbsolute) {
            return '/'.$path;
        }

        return tenancy()->initialized ? tenant()->url($path) : url($path);
    }

    public static function routes(Panel $panel, ?PageConfiguration $configuration = null): void
    {
        Route::get(static::getRoutePath($panel), OldAddress::class)
            ->middleware(static::getRouteMiddleware($panel))
            ->withoutMiddleware(static::getWithoutRouteMiddleware($panel))
            ->name(static::getRelativeRouteName($panel));
    }
}
