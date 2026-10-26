<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

// A tenant on an older release is served by that release's code (spec §4.8).
if (require __DIR__.'/../bootstrap/release-router.php') {
    return;
}

define('LARAVEL_START', microtime(true));

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(Request::capture());
