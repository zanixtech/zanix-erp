<?php

use App\Providers\AppServiceProvider;
use App\Providers\Filament\AppPanelProvider;
use App\Providers\Filament\OwnerPanelProvider;
use App\Providers\MetadataServiceProvider;
use App\Providers\TenancyServiceProvider;

return [
    AppServiceProvider::class,
    TenancyServiceProvider::class,
    MetadataServiceProvider::class,
    AppPanelProvider::class,
    OwnerPanelProvider::class,
];
