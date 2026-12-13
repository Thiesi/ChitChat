<?php

declare(strict_types=1);

use ChitChat\Database;
use ChitChat\Http\ApiException;
use ChitChat\Http\ApiResult;
use ChitChat\Http\Endpoint;
use ChitChat\Http\RateLimiter;
use ChitChat\Http\Request;
use ChitChat\Moderation\ReportCountService;
use ChitChat\Operator\OperatorTokenAuthorizer;

// How many distinct people reported an account recently, for a sign-in provider's account
// system (#497). Bearer token from OPERATOR_API_TOKEN only; no session, no cookie. The token
// asks about OPERATOR_API_PROVIDER's accounts only; anything else looks unconfigured.
/** @var ChitChat\Config $config */
$config = require dirname(__DIR__, 4) . '/bootstrap/app.php';

if ($config->operatorApiToken === '') {
    http_response_code(404);
    exit;
}

Endpoint::run($config, static function () use ($config): ApiResult {
    Request::requireMethod('GET');
    $pdo = Database::connect($config);
    // Before the token check, so guessing costs attempts too.
    (new RateLimiter($pdo, $config->rateLimits))->consume('operator_report_counts', 'ip:' . Request::clientIp());
    if (!OperatorTokenAuthorizer::accepts($config->operatorApiToken, (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''))) {
        header('WWW-Authenticate: Bearer realm="operator"');
        throw new ApiException(401, 'unauthorized', 'A valid operator bearer token is required.');
    }

    $provider = $_GET['provider'] ?? null;
    $subject = $_GET['subject'] ?? null;
    if (!is_string($provider) || !hash_equals($config->operatorApiProvider, $provider)) {
        // The same bare 404 as an unconfigured endpoint: the token is bound to one provider.
        http_response_code(404);
        exit;
    }
    if (!is_string($subject) || $subject === '' || !mb_check_encoding($subject, 'UTF-8') || mb_strlen($subject, 'UTF-8') > 255
        || preg_match('/[\x00-\x1F\x7F]/', $subject) === 1) {
        throw new ApiException(400, 'validation_error', 'subject must be 1 to 255 UTF-8 characters without control characters.');
    }
    header('Cache-Control: no-store');

    return ApiResult::ok((new ReportCountService($pdo))->forProviderSubject($provider, $subject));
});
