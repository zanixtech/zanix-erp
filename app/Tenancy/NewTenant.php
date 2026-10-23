<?php

namespace App\Tenancy;

/** Everything needed to provision a tenant (signup form or CLI). */
final readonly class NewTenant
{
    public function __construct(
        public string $subdomain,
        public string $companyName,
        public string $adminName,
        public string $adminEmail,
        public string $adminPassword,
        public string $currency = 'IQD',
        public string $locale = 'en',
    ) {}
}
