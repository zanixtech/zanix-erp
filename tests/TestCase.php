<?php

namespace Tests;

use App\I18n\DatabaseTranslationLoader;
use App\Models\Language;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\ParallelTesting;

abstract class TestCase extends BaseTestCase
{
    private static int $phones = 0;

    /** A phone no other test customer has: every customer needs their own (spec, "Customer phone"). */
    protected static function uniquePhone(): string
    {
        return sprintf('0750 1%02d %04d', intdiv(++self::$phones, 10000) % 100, self::$phones % 10000);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Per-request caches live in static properties; each test is a new "request".
        Language::flush();
        DatabaseTranslationLoader::forgetVersions();

        // Running in parallel (php artisan test --parallel): each process has its own
        // tenant database prefix, so one process never drops another's tenants.
        if ($token = ParallelTesting::token()) {
            config(['tenancy.database.prefix' => config('tenancy.database.prefix').'p'.$token.'_']);
        }
    }
}
