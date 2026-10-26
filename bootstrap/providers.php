<?php

use App\Providers\AppServiceProvider;
use App\Providers\Filament\AppPanelProvider;
use App\Providers\Filament\OwnerPanelProvider;
use App\Providers\Filament\PortalPanelProvider;
use App\Providers\I18nServiceProvider;
use App\Providers\MetadataServiceProvider;
use App\Providers\TenancyServiceProvider;

return [
    AppServiceProvider::class,
    I18nServiceProvider::class,
    TenancyServiceProvider::class,
    MetadataServiceProvider::class,
    AppPanelProvider::class,
    OwnerPanelProvider::class,
    PortalPanelProvider::class,
];
