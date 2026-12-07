<?php

declare(strict_types=1);

use ChitChat\Auth\SessionManager;
use ChitChat\Auth\UserRepository;
use ChitChat\Database;
use ChitChat\Http\ApiResult;
use ChitChat\Http\Endpoint;
use ChitChat\Http\Request;
use ChitChat\Theme\Package\ThemePackageRefused;
use ChitChat\Theme\Package\ThemeProblem;
use ChitChat\Theme\Storage\ThemeService;
use ChitChat\Upload\IncomingFile;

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
    $file = static fn (): IncomingFile => IncomingFile::fromGlobal('package', ThemeService::limits()->maxBytes);
    try {
        return ApiResult::ok((new ThemeService($pdo, $config))->upload($actor, $file, Request::clientIp()));
    } catch (ThemePackageRefused $refused) {
        // Every problem as data. Keys can carry archive entry names: the admin card shows them as text only.
        return new ApiResult(['error' => [
            'code' => 'theme_package_refused',
            'message' => 'The theme package was refused.',
            'problems' => array_map(static fn (ThemeProblem $problem): array => ['key' => $problem->key, 'message' => $problem->message], $refused->problems),
        ]], 422);
    }
});
