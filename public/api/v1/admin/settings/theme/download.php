<?php

declare(strict_types=1);

use ChitChat\Auth\SessionManager;
use ChitChat\Auth\UserRepository;
use ChitChat\Database;
use ChitChat\Http\ApiResult;
use ChitChat\Http\Endpoint;
use ChitChat\Http\Request;
use ChitChat\Theme\Storage\ThemeService;

// The live theme as a package, for backups and checking what is live. Errors are JSON.
/** @var ChitChat\Config $config */
$config = require dirname(__DIR__, 6) . '/bootstrap/http.php';
Endpoint::run($config, static function () use ($config): ApiResult {
    Request::requireMethod('GET');
    $pdo = Database::connect($config);
    $actor = SessionManager::requireUser(new UserRepository($pdo));
    $package = (new ThemeService($pdo, $config))->download($actor);
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $package['name'] . '"');
    header('Content-Length: ' . strlen($package['bytes']));
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Cache-Control: no-store');
    echo $package['bytes'];
    exit;
});
