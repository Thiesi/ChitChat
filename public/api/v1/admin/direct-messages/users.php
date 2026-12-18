<?php

declare(strict_types=1);

use ChitChat\Auth\SessionManager;
use ChitChat\Auth\UserRepository;
use ChitChat\Database;
use ChitChat\DirectMessage\DirectMessageInspectionService;
use ChitChat\Http\ApiResult;
use ChitChat\Http\Endpoint;
use ChitChat\Http\LookupInput;
use ChitChat\Http\RateLimiter;

/** @var ChitChat\Config $config */
$config = require dirname(__DIR__, 5) . '/bootstrap/http.php';

Endpoint::run($config, static function () use ($config): ApiResult {
    // GET with query parameters, or POST with the same parameters in a JSON body (#514).
    LookupInput::requireMethod();
    $pdo = Database::connect($config);
    $actor = SessionManager::requireUser(new UserRepository($pdo));
    // After the sign-in check, so a signed-out page still gets its 401 and goes to sign-in.
    $input = LookupInput::read();
    (new RateLimiter($pdo, $config->rateLimits))->consume(
        'admin_direct_message_user_search',
        'user:' . $actor->id,
    );

    return ApiResult::ok([
        'users' => (new DirectMessageInspectionService($pdo, $config))->searchUsers(
            $actor,
            $input->optionalString('search') ?? '',
            $input->optionalInteger('limit') ?? 20,
        ),
    ]);
});
