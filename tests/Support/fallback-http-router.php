<?php

declare(strict_types=1);

// Test-only router (#504): models the deployed dispatch, Apache FallbackResource /index.php
// and nginx try_files … /index.php. A path with no file under public/ goes to index.php; the
// development server's own fallback differs by extension and PHP version.
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$public = dirname(__DIR__, 2) . '/public';
if ($path !== '/' && !is_file($public . $path)) {
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    require $public . '/index.php';
    return true;
}
return false;
