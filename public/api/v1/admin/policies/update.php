<?php

declare(strict_types=1);

use ChitChat\Auth\SessionManager;
use ChitChat\Auth\UserRepository;
use ChitChat\Database;
use ChitChat\Http\ApiException;
use ChitChat\Http\ApiResult;
use ChitChat\Http\Endpoint;
use ChitChat\Http\Request;
use ChitChat\Policy\PolicyService;

/** @var ChitChat\Config $config */
$config = require dirname(__DIR__, 5) . '/bootstrap/http.php';

Endpoint::run($config, static function () use ($config): ApiResult {
    Request::requireMethod('POST');
    SessionManager::requireCsrf(Request::csrfHeader());
    $payload = Request::json();
    $pdo = Database::connect($config);
    $actor = SessionManager::requireUser(new UserRepository($pdo));
    PolicyService::requireAdministrator($actor);
    SessionManager::requirePrivilegedStepUp($actor, $config);
    $kind = Request::string($payload, 'document');
    $material = array_key_exists('material', $payload) ? Request::boolean($payload, 'material') : false;
    $url = Request::optionalString($payload, 'url');
    // Before #429 the legal notice was a link only, saved with just `url`; such a request still works.
    $source = $kind === 'legal_notice' && !array_key_exists('source', $payload)
        ? ($url === null || trim($url) === '' ? 'none' : 'external')
        : Request::string($payload, 'source');
    // #429: an omitted `lang` or `translation` keeps what is stored, so a client that doesn't
    // send them (an older admin page still cached) never resets them; `translation: null` removes it.
    $translation = false;
    if (array_key_exists('translation', $payload)) {
        $translation = $payload['translation'];
        if ($translation instanceof stdClass) {
            $translation = get_object_vars($translation);
        } elseif ($translation !== null) {
            throw new ApiException(400, 'validation_error', 'translation must be an object or null.');
        }
    }
    return ApiResult::ok(['document' => (new PolicyService($pdo, $config))->update($actor, $kind, $source,
        Request::optionalString($payload, 'markdown'), $url, $material,
        Request::optionalString($payload, 'change_summary'), Request::clientIp(),
        array_key_exists('lang', $payload) ? Request::string($payload, 'lang') : null,
        $translation)]);
});
