<?php

namespace App\Providers;

use App\I18n\DatabaseTranslationLoader;
use Illuminate\Support\ServiceProvider;

class I18nServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->extend('translation.loader', fn ($loader) => new DatabaseTranslationLoader($loader));
    }
}
