<?php

namespace Tests;

use App\Models\Language;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Per-request caches live in static properties; each test is a new "request".
        Language::flush();
    }
}
