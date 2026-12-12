<?php

use App\Providers\AppServiceProvider;
use App\Providers\I18nServiceProvider;
use App\Providers\MetadataServiceProvider;
use App\Providers\TenancyServiceProvider;

return [
    AppServiceProvider::class,
    I18nServiceProvider::class,
    TenancyServiceProvider::class,
    MetadataServiceProvider::class,
];
