<?php

namespace App\Filament;

use App\Frontend\ReactUrl;
use App\Http\Controllers\Next\OldAddress;
use Closure;
use Filament\Panel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;

/**
 * A Filament resource whose screens moved to React (spec §3), like
 * MovedToReact for pages. The React screens keep the resource's paths under
 * /next ({slug}, {slug}/create, {slug}/{record}/edit), so getUrl() and the
 * old addresses lead there. The class stays until Filament is removed (phase 6).
 */
trait ResourceMovedToReact
{
    /** The resource's place under /next; its slug unless a resource says otherwise (the owner portal's start with its path). */
    protected static function reactPath(): string
    {
        return (string) static::$slug;
    }

    public static function getUrl(?string $name = null, array $parameters = [], bool $isAbsolute = true, ?string $panel = null, ?Model $tenant = null, bool $shouldGuessMissingParameters = false, ?string $configuration = null): string
    {
        $record = $parameters['record'] ?? null;
        unset($parameters['record']);
        $record = $record instanceof Model ? $record->getKey() : $record;

        $path = static::reactPath().match ($name ?? 'index') {
            'create' => '/create',
            'edit', 'view' => "/{$record}/edit",
            default => '',
        };

        return ReactUrl::to($path, $parameters, $isAbsolute);
    }

    public static function routes(Panel $panel, ?Closure $registerPageRoutes = null): void
    {
        Route::name(static::getRelativeRouteName($panel).'.')
            ->prefix(static::getRoutePrefix($panel))
            ->middleware(static::getRouteMiddleware($panel))
            ->withoutMiddleware(static::getWithoutRouteMiddleware($panel))
            ->group(fn () => Route::get('/{rest?}', OldAddress::class)->where('rest', '.*')->name('index'));
    }
}
