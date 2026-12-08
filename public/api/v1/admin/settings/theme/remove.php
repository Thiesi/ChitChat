<?php

declare(strict_types=1);

use ChitChat\Auth\SessionManager;
use ChitChat\Auth\UserRepository;
use ChitChat\Database;
use ChitChat\Http\ApiResult;
use ChitChat\Http\Endpoint;
use ChitChat\Http\Request;
use ChitChat\Theme\Storage\ThemeService;

/** @var ChitChat\Config $config */
$config = require dirname(__DIR__, 6) . '/bootstrap/http.php';
Endpoint::run($config, static function () use ($config): ApiResult {
    Request::requireMethod('POST');
    SessionManager::requireCsrf(Request::csrfHeader());
    $pdo = Database::connect($config);
    $actor = SessionManager::requireUser(new UserRepository($pdo));
    ThemeService::requireAdministrator($actor);
    SessionManager::requirePrivilegedStepUp($actor, $config);
    header('Cache-Control: no-store');
    (new ThemeService($pdo, $config))->remove($actor, Request::clientIp());

    return ApiResult::ok(['installation_theme' => null]);
});
