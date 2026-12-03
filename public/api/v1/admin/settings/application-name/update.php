<?php

declare(strict_types=1);

use ChitChat\Admin\ApplicationNameService;
use ChitChat\Auth\SessionManager;
use ChitChat\Auth\UserRepository;
use ChitChat\Database;
use ChitChat\Http\ApiException;
use ChitChat\Http\ApiResult;
use ChitChat\Http\Endpoint;
use ChitChat\Http\Request;

/** @var ChitChat\Config $config */
$config = require dirname(__DIR__, 6) . '/bootstrap/http.php';

Endpoint::run($config, static function () use ($config): ApiResult {
    Request::requireMethod('POST');
    SessionManager::requireCsrf(Request::csrfHeader());
    $payload = Request::json();
    $pdo = Database::connect($config);
    $actor = SessionManager::requireUser(new UserRepository($pdo));
    if (!$actor->hasRole('super_admin')) {
        throw new ApiException(403, 'forbidden', 'The application name requires Super-Administrator access.');
    }
    SessionManager::requirePrivilegedStepUp($actor, $config);

    // #429: omitted keeps the name (a request may change only show_platform_line); null restores the default.
    $name = array_key_exists('application_name', $payload) ? $payload['application_name'] : false;
    if ($name !== false && $name !== null && !is_string($name)) {
        throw new ApiException(400, 'validation_error', 'application_name must be a string or null.');
    }

    // #429: optional; omitted leaves whether the lockup says "on ChitChat" unchanged.
    $showPlatformLine = array_key_exists('show_platform_line', $payload) ? Request::boolean($payload, 'show_platform_line') : null;

    return ApiResult::ok([
        'application_name' => (new ApplicationNameService($pdo, $config))->update($actor, $name, Request::clientIp(), $showPlatformLine),
    ]);
});
