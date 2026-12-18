<?php

declare(strict_types=1);

use ChitChat\Auth\SessionManager;
use ChitChat\Auth\UserRepository;
use ChitChat\Database;
use ChitChat\Http\ApiResult;
use ChitChat\Http\Endpoint;
use ChitChat\Http\LookupInput;
use ChitChat\Http\RateLimiter;
use ChitChat\Room\MessageService;

/** @var ChitChat\Config $config */
$config = require dirname(__DIR__, 4) . '/bootstrap/http.php';

Endpoint::run($config, static function () use ($config): ApiResult {
    // GET with query parameters, or POST with the same parameters in a JSON body (#514).
    $input = LookupInput::read();
    $pdo = Database::connect($config);
    $actor = SessionManager::requireUser(new UserRepository($pdo));
    (new RateLimiter($pdo, $config->rateLimits))->consume(
        'room_mentionable_user_search',
        'user:' . $actor->id,
    );

    $users = (new MessageService($pdo))->searchMentionableUsers(
        $actor,
        $input->integer('room_id'),
        $input->optionalString('search') ?? '',
        $input->optionalInteger('limit') ?? 8,
    );

    return ApiResult::ok(['users' => $users]);
});
