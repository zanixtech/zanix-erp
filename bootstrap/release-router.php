<?php

/*
 * Releases side by side (spec §4.8). On the server every release has its own
 * folder (<site>/releases/<dir>) and the web root is <site>/current/public. A
 * tenant still on an older release is listed in <site>/shared/tenant-versions.json
 * (written by App\Updates\Releases), and its requests are handed to that
 * release's own public/index.php here, before anything else loads.
 *
 * Each release's asset URLs start with /r/<dir>/ (ASSET_URL, set by the
 * deploy). Those are links in current/public/r/; if the web server doesn't
 * follow them, the file is sent from here.
 *
 * Returns true when the request was handled by another release.
 */

if (defined('ZANIX_ROUTED')) {
    return false;
}
define('ZANIX_ROUTED', true);

$zanixSite = dirname(__DIR__, 3);
if (basename(dirname(__DIR__, 2)) !== 'releases' || ! is_file($zanixSite.'/shared/tenant-versions.json')) {
    return false; // not a side-by-side install (local, tests)
}

$zanixPath = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (preg_match('#^/r/([A-Za-z0-9._-]+)/(.+)$#', $zanixPath, $m)) {
    $public = realpath($zanixSite.'/releases/'.$m[1].'/public');
    $file = $public ? realpath($public.'/'.rawurldecode($m[2])) : false;
    $types = ['css' => 'text/css', 'js' => 'text/javascript', 'mjs' => 'text/javascript', 'json' => 'application/json', 'map' => 'application/json', 'svg' => 'image/svg+xml',
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'ico' => 'image/x-icon',
        'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'webmanifest' => 'application/manifest+json'];
    $type = $types[strtolower(pathinfo((string) $file, PATHINFO_EXTENSION))] ?? null;
    if (! $file || ! $type || ! str_starts_with($file, $public.DIRECTORY_SEPARATOR) || ! is_file($file)) {
        http_response_code(404);

        return true;
    }
    header('Content-Type: '.$type);
    header('Cache-Control: public, max-age=31536000, immutable');
    header('Content-Length: '.filesize($file));
    readfile($file);

    return true;
}

$zanixMap = json_decode((string) @file_get_contents($zanixSite.'/shared/tenant-versions.json'), true);
$zanixHost = strtolower(explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''))[0]);
$zanixDir = is_array($zanixMap) ? ($zanixMap['hosts'][$zanixHost] ?? null) : null;
if (is_string($zanixDir) && $zanixDir !== basename(dirname(__DIR__)) && preg_match('#^[A-Za-z0-9._-]+$#', $zanixDir)
    && is_file($zanixIndex = $zanixSite.'/releases/'.$zanixDir.'/public/index.php')) {
    chdir(dirname($zanixIndex));
    require $zanixIndex;

    return true;
}

return false;
