<?php

declare(strict_types=1);

// Test-only router (#504): models the deployed dispatch, Apache FallbackResource /index.php
// and nginx try_files … /index.php. A path with no file under public/ goes to index.php; the
// development server's own fallback differs by extension and PHP version.
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$public = dirname(__DIR__, 2) . '/public';
// A test-only failure after a public page took off its noindex: the status page must put it back.
if ($path === '/__search-engines-failure') {
    $config = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    \ChitChat\SearchEngines\SearchEngines::allowIndexing($config, '/__search-engines-failure');
    throw new RuntimeException('A page failed after allowing indexing (test).');
}
// /privacy.php/extra: the script with PATH_INFO, as Apache and nginx run it.
if (preg_match('#\A(/[^/]+\.php)/#', $path, $script) === 1 && is_file($public . $script[1])) {
    return false;
}
if ($path !== '/' && !is_file($public . $path)) {
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    require $public . '/index.php';
    return true;
}
return false;
