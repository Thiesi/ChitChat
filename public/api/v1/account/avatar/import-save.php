<?php

declare(strict_types=1);

use ChitChat\Account\AvatarService;
use ChitChat\Auth\SessionManager;
use ChitChat\Auth\UserRepository;
use ChitChat\Database;
use ChitChat\Http\ApiResult;
use ChitChat\Http\Endpoint;
use ChitChat\Http\RateLimiter;
use ChitChat\Http\Request;

/** @var ChitChat\Config $config */
$config = require dirname(__DIR__, 5) . '/bootstrap/http.php';
// Saves the picture fetched from Google or Twitch, cropped server-side to {x, y, size} in its
// own pixels (#496). Only that waiting picture, only once; no file is sent and no upload
// trust is needed.
Endpoint::run($config, static function () use ($config): ApiResult {
    Request::requireMethod('POST');
    SessionManager::requireCsrf(Request::csrfHeader());
    $payload = Request::json();
    $pdo = Database::connect($config);
    $actor = SessionManager::requireUser(new UserRepository($pdo));
    (new RateLimiter($pdo, $config->rateLimits))->consume('attachment_upload', 'user:' . $actor->id);

    return ApiResult::ok([
        'avatar' => (new AvatarService($pdo, $config))->saveImport(
            $actor,
            Request::integer($payload, 'x'),
            Request::integer($payload, 'y'),
            Request::integer($payload, 'size'),
            Request::clientIp(),
        ),
    ]);
});
