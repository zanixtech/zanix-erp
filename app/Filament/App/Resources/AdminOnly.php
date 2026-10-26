<?php

namespace App\Filament\App\Resources;

use Illuminate\Validation\ValidationException;

/** Settings screens only administrators use. */
trait AdminOnly
{
    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Users and permissions');
    }

    /** Errors from the managers are keyed by field; the form state lives under "data". */
    public static function rethrowForFormPublic(ValidationException $e): never
    {
        throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($m, $k) => ["data.{$k}" => $m])->all());
    }
}
