<?php

declare(strict_types=1);

use ChitChat\Admin\SignInDescriptionService;
use ChitChat\Auth\SessionManager;
use ChitChat\Auth\UserRepository;
use ChitChat\Database;
use ChitChat\Http\ApiException;
use ChitChat\Http\ApiResult;
use ChitChat\Http\Endpoint;
use ChitChat\Http\Request;

/** @var ChitChat\Config $config */
$config = require dirname(__DIR__, 6) . '/bootstrap/http.php';

// Saves the sign-in page's description (#429); null or empty removes it.
Endpoint::run($config, static function () use ($config): ApiResult {
    Request::requireMethod('POST');
    SessionManager::requireCsrf(Request::csrfHeader());
    $payload = Request::json();
    $pdo = Database::connect($config);
    $actor = SessionManager::requireUser(new UserRepository($pdo));
    if (!$actor->hasRole('super_admin')) {
        throw new ApiException(403, 'forbidden', 'The sign-in description requires Super-Administrator access.');
    }
    SessionManager::requirePrivilegedStepUp($actor, $config);

    // #429: omitted means unchanged; only an explicit null or empty `text` removes the description.
    $text = array_key_exists('text', $payload) ? $payload['text'] : false;
    if ($text !== false && $text !== null && !is_string($text)) {
        throw new ApiException(400, 'validation_error', 'text must be a string or null.');
    }

    return ApiResult::ok(['sign_in_description' => (new SignInDescriptionService($pdo))->update(
        $actor,
        $text,
        array_key_exists('lang', $payload) ? SignInDescriptionService::language($payload['lang']) : null,
        Request::clientIp(),
    )]);
});
