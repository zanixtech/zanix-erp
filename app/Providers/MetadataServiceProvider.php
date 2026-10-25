<?php

namespace App\Providers;

use App\Accounting\AccountingDocTypes;
use App\Crm\CrmDocTypes;
use App\Inventory\InventoryDocTypes;
use App\Metadata\DocTypeRegistry;
use App\Metadata\DocTypes\CoreDocTypes;
use App\Permissions\Permissions;
use App\Pos\PosDocTypes;
use App\Selling\SellingDocTypes;
use Illuminate\Support\ServiceProvider;

class MetadataServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(DocTypeRegistry::class, function () {
            $registry = new DocTypeRegistry;
            CoreDocTypes::register($registry);
            AccountingDocTypes::register($registry);
            InventoryDocTypes::register($registry);
            SellingDocTypes::register($registry);
            PosDocTypes::register($registry);
            CrmDocTypes::register($registry);

            return $registry;
        });

        // Permission results are cached for one request or job.
        $this->app->scoped(Permissions::class);
    }
}
