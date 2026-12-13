<?php

declare(strict_types=1);

use ChitChat\Auth\SessionManager;
use ChitChat\Auth\UserRepository;
use ChitChat\Database;
use ChitChat\Http\ApiResult;
use ChitChat\Http\Endpoint;
use ChitChat\Http\RateLimiter;
use ChitChat\Http\Request;
use ChitChat\Upload\UploadTrustService;

/** @var ChitChat\Config $config */
$config = require dirname(__DIR__, 4) . '/bootstrap/http.php';
// A steward trusts someone to upload, or stops trusting them (#496). {user_id, trusted}.
Endpoint::run($config, static function () use ($config): ApiResult {
    Request::requireMethod('POST');
    SessionManager::requireCsrf(Request::csrfHeader());
    $payload = Request::json();
    $pdo = Database::connect($config);
    $actor = SessionManager::requireUser(new UserRepository($pdo));
    (new RateLimiter($pdo, $config->rateLimits))->consume('moderation_action', 'user:' . $actor->id);

    return ApiResult::ok(['upload_trust' => (new UploadTrustService($pdo))->setSteward(
        $actor,
        Request::integer($payload, 'user_id'),
        Request::boolean($payload, 'trusted'),
        Request::clientIp(),
    )]);
});
