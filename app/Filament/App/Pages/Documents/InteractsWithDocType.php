<?php

namespace App\Filament\App\Pages\Documents;

use App\Filament\MovedToReact;
use App\Http\Controllers\Next\OldAddress;
use App\Models\DocType;
use App\Models\User;
use App\Permissions\PermissionDenied;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Filament\Pages\PageConfiguration;
use Filament\Panel;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/** Shared by the generic document pages: the doc type comes from the URL. */
trait InteractsWithDocType
{
    #[Locked]
    public string $doctype;

    private ?DocType $resolvedDocType = null;

    public function docType(): DocType
    {
        return $this->resolvedDocType ??= DocType::named($this->doctype);
    }

    protected function user(): User
    {
        /** @var User */
        return auth()->user();
    }

    protected function can(PermissionType $permission): bool
    {
        return app(Permissions::class)->can($this->user(), $this->docType(), $permission);
    }

    /** Stops the page with the reason the user lacks access (spec §4.10). */
    protected function authorizeAccess(PermissionType $permission): void
    {
        try {
            app(Permissions::class)->authorize($this->user(), $this->docType(), $permission);
        } catch (PermissionDenied $e) {
            abort(403, $e->getMessage());
        }
    }

    /** Validation errors from DocumentService, shown at the field (spec §4.10). */
    protected function rethrowForForm(ValidationException $e, string $statePath = 'data'): never
    {
        $messages = [];
        foreach ($e->errors() as $key => $errors) {
            $messages["{$statePath}.{$this->formKey($key, $statePath)}"] = $errors;
        }

        throw ValidationException::withMessages($messages);
    }

    /**
     * Row errors come back as "items.1.qty"; the repeater keys its rows by
     * random ids, so the row number is swapped for the row's key.
     */
    private function formKey(string $key, string $statePath): string
    {
        if ($statePath !== 'data' || ! preg_match('/^([a-z0-9_]+)\.(\d+)\.(.+)$/', $key, $m) || ! is_array($this->data[$m[1]] ?? null)) {
            return $key;
        }

        $rowKey = array_keys($this->data[$m[1]])[(int) $m[2]] ?? $m[2];

        return "{$m[1]}.{$rowKey}.{$m[3]}";
    }

    /**
     * Routes with constraints, so "new" is never read as a record id. Pages that
     * moved to the React screens keep their address, which redirects there.
     */
    public static function routes(Panel $panel, ?PageConfiguration $configuration = null): void
    {
        $moved = in_array(MovedToReact::class, class_uses(static::class), true);
        Route::get(static::getRoutePath($panel), $moved ? OldAddress::class : static::class)
            ->middleware(static::getRouteMiddleware($panel))
            ->withoutMiddleware(static::getWithoutRouteMiddleware($panel))
            ->where(['doctype' => '[a-z0-9_]+', 'id' => '[0-9]+'])
            ->name(static::getRelativeRouteName($panel));
    }
}
