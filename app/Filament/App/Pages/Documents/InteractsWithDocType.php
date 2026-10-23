<?php

namespace App\Filament\App\Pages\Documents;

use App\Models\DocType;
use App\Models\User;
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

    /** Routes with constraints, so "new" is never read as a record id. */
    public static function routes(Panel $panel, ?PageConfiguration $configuration = null): void
    {
        Route::get(static::getRoutePath($panel), static::class)
            ->middleware(static::getRouteMiddleware($panel))
            ->withoutMiddleware(static::getWithoutRouteMiddleware($panel))
            ->where(['doctype' => '[a-z0-9_]+', 'id' => '[0-9]+'])
            ->name(static::getRelativeRouteName($panel));
    }
}
