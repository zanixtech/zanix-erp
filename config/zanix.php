<?php

use App\Billing\Gateways\CashGateway;

return [

    /*
    | The main domain. Tenants are served on "<subdomain>.<domain>"; the
    | marketing website and the owner portal on the domain itself.
    | Never hard-code it (spec §11.3).
    */
    'domain' => env('ZANIX_DOMAIN', 'zanix.test'),

    // URL scheme used when building tenant URLs (https in production).
    'scheme' => env('ZANIX_SCHEME', 'https'),

    // Path of the owner portal on the main domain.
    'owner_path' => env('ZANIX_OWNER_PATH', 'owner'),

    // The application version this code base runs. Recorded in every
    // tenant database (spec §4.1, §4.8).
    'version' => trim((string) @file_get_contents(base_path('VERSION'))) ?: '0.0.0',

    // Releases side by side (spec §4.8): the site folder holding releases/,
    // shared/ and current. Unset (local, tests): one release serves everyone.
    'releases_root' => env('ZANIX_RELEASES_ROOT'),

    // After an update, also load the tenant's sign-in page over HTTP.
    'update_http_check' => env('ZANIX_UPDATE_HTTP_CHECK', true),

    // The PHP command line, for starting another release's artisan.
    'php_cli' => env('ZANIX_PHP_CLI'),

    // Legal placeholders used in the Terms of Service and the Privacy Policy.
    'company_name' => env('ZANIX_COMPANY_NAME', 'Zanix Technologies'),
    'company_address' => env('ZANIX_COMPANY_ADDRESS', '{{address}}'),
    'company_email' => env('ZANIX_COMPANY_EMAIL', 'info@zanixtechnologies.com'),
    'hosting_provider' => env('ZANIX_HOSTING_PROVIDER', 'Hostinger'),
    'hosting_region' => env('ZANIX_HOSTING_REGION', 'the European Union'),

    // Subdomains a customer can never take.
    'reserved_subdomains' => [
        'www', 'app', 'api', 'admin', 'owner', 'mail', 'smtp', 'imap', 'pop', 'ftp',
        'demo', 'staging', 'status', 'help', 'docs', 'learn', 'support', 'static',
        'assets', 'cdn', 'billing', 'portal', 'dev', 'test',
    ],

    // Zanix's own outgoing email as an option for companies (spec §4.7). Off for now
    // (decided 2026-10-24): companies send from their own email account.
    'platform_email' => (bool) env('ZANIX_PLATFORM_EMAIL', false),

    // Chart of accounts every new company gets (spec §6.1: the Iraqi unified chart by
    // default; "standard" is the simple international one). Templates: resources/charts.
    'default_chart' => env('ZANIX_DEFAULT_CHART', 'iraqi_unified'),

    // Trial length in days for new tenants (spec §8.3).
    'trial_days' => 14,

    // The shared sample company behind "Try demo" on the website (spec §9.1).
    'demo_subdomain' => env('ZANIX_DEMO_SUBDOMAIN', 'demo'),

    // pg_dump for customer backups (spec §8.2); the full path if it isn't on the PATH.
    'pg_dump' => env('ZANIX_PG_DUMP', 'pg_dump'),

    // pg_restore, for putting a backup back when an update fails (spec §4.8).
    'pg_restore' => env('ZANIX_PG_RESTORE', 'pg_restore'),

    // How customers pay Zanix (spec §8.4): cash at launch; card and wallet gateways are added here.
    'payment_gateways' => [
        CashGateway::class,
    ],

    // Brand colours (spec §4.14). Source of truth: brand/zanix-brand-assets/brand-colors.css
    'colors' => [
        'red' => '#C8102E',
        'deep_red' => '#7A0E1E',
        'ink' => '#1C1517',
        'graphite' => '#5E5457',
        'orbit' => '#CDBFC2',
        'blush' => '#F6C9CF',
        'paper' => '#FAF8F7',
    ],

];
