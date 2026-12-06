<?php

declare(strict_types=1);

// The development server's handling of missing .ico files differs by PHP version.
// Model the deployed Nginx try_files / Apache FallbackResource dispatch explicitly.
if (in_array(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), ['/favicon.ico', '/apple-touch-icon.png', '/apple-touch-icon-precomposed.png'], true)) {
    require dirname(__DIR__, 2) . '/public/index.php';
    return true;
}
return false;
