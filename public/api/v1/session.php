<?php

declare(strict_types=1);

use ChitChat\Account\DisplayPreferenceService;
use ChitChat\Account\IgnoreService;
use ChitChat\Admin\LockdownService;
use ChitChat\Admin\StewardAccess;
use ChitChat\Auth\GuestService;
use ChitChat\Auth\Oidc\OidcService;
use ChitChat\Auth\SessionManager;
use ChitChat\Auth\UserRepository;
use ChitChat\Database;
use ChitChat\Http\ApiResult;
use ChitChat\Http\Endpoint;
use ChitChat\Http\Request;
use ChitChat\Http\PublicSessionMetadata;
use ChitChat\Moderation\MuteService;
use ChitChat\Realtime\TypingService;
use ChitChat\Upload\AttachmentPolicy;
use ChitChat\Policy\PolicyService;

/** @var ChitChat\Config $config */
$config = require dirname(__DIR__, 3) . '/bootstrap/http.php';

Endpoint::run($config, static function () use ($config): ApiResult {
    Request::requireMethod('GET');
    $pdo = Database::connect($config);
    (new \ChitChat\Auth\NativeAuth\NativeAuthContinuation($pdo, $config))->reconcileSession();
    $users = new UserRepository($pdo);
    $user = SessionManager::currentUser($users);
    // Reconcile before reading csrf_token: expiring a pending context rotates it.
    $mfaPending = $user === null && isset($_SESSION['pending_mfa'])
        ? (new \ChitChat\Auth\MfaService($pdo, $config))->pendingSession(Request::clientIp())
        : null;
    $statement = $pdo->query(<<<'SQL'
SELECT registration_enabled::int, direct_message_retention_days, sign_in_decoration,
       accessibility_feedback_enabled::int, accessibility_feedback_url, android_app_promotion::int,
       sign_in_description, sign_in_description_lang
FROM system_settings
WHERE id = 1
SQL);
    if ($statement === false) {
        throw new RuntimeException('Unable to query public system policy.');
    }
    $policy = $statement->fetch();
    if (!is_array($policy)) {
        throw new RuntimeException('Public system policy is missing.');
    }
    $dmRetentionDays = (int) $policy['direct_message_retention_days'];
    $metadata = new PublicSessionMetadata($pdo, $config);

    return ApiResult::ok([
        'application' => $metadata->application(),
        'capabilities' => $metadata->capabilities(),
        'policies' => (new PolicyService($pdo, $config))->discovery(),
        'csrf_token' => SessionManager::csrfToken(),
        'user' => $user?->toSessionArray(),
        'mfa_pending' => $mfaPending,
        'attachments' => AttachmentPolicy::forSession($config, $user),
        // Whether this account may upload attachments or a profile picture (#496): null signed out,
        // false for guests or while it needs trust it doesn't have, true otherwise. Clients hide the
        // upload controls unless it is exactly true; uploads_allowed_changed says when to re-read it.
        'uploads_allowed' => (new \ChitChat\Upload\UploadTrustService($pdo))->allowedFor($user),
        // Date and time display; null while signed out (the client then follows the browser).
        'preferences' => $user === null ? null : (new DisplayPreferenceService($pdo))->get($user->id),
        // People this account ignores in rooms; their messages are collapsed.
        'ignored_user_ids' => $user === null ? [] : (new IgnoreService($pdo))->ignoredBy($user->id),
        // Whether this account shows and sees "… is typing".
        'share_typing' => $user === null ? false : (new TypingService($pdo))->isShared($user->id),
        // A mute everywhere, which also stops sending direct messages.
        'muted_everywhere' => $user === null ? null : (new MuteService($pdo))->current($user->id, null),
        // Lockdown also closes registration, so the sign-in page hides the Register tab.
        // Sign-in providers this installation offers (Google, Twitch), for the sign-in page.
        'sign_in_providers' => (new OidcService($pdo, $config))->providers(),
        // A Google or Twitch sign-up waiting for its username, if any.
        'pending_sign_up' => $user === null ? (new OidcService($pdo, $config))->pendingSignUp() : null,
        // Whether the sign-in page offers "Look around as a guest".
        'guest_access' => (new GuestService($pdo))->available(),
        // The sign-in screen's seasonal decoration: null (off), winter, spring or celebration (#242).
        'sign_in_decoration' => \ChitChat\Admin\SignInDecorationService::toPublic((string) $policy['sign_in_decoration']),
        // Where "Report an accessibility problem" leads, resolved (#219): the project's issue form
        // unless the operator saved their own address; null when switched off. Public, because
        // the problem may be with signing in.
        'accessibility_feedback' => \ChitChat\Admin\AccessibilityFeedbackService::toPublic(
            (int) $policy['accessibility_feedback_enabled'] === 1,
            $policy['accessibility_feedback_url'] === null ? null : (string) $policy['accessibility_feedback_url'],
        ),
        // ChitChat for Android (#417): {store_url, open_url, server_address} or null. Null unless the
        // operator switched it on and the Play listing is public; the address and both links come
        // only from APP_ORIGIN, never the request's Host.
        'android_app' => \ChitChat\Admin\AndroidAppPromotion::toPublic((int) $policy['android_app_promotion'] === 1, $config),
        'registration_enabled' => (int) $policy['registration_enabled'] === 1 && !(new LockdownService($pdo))->status()['enabled'],
        // #429: the installation's own words for the sign-in page; both null without them.
        ...\ChitChat\Admin\SignInDescriptionService::toPublic(is_string($policy['sign_in_description'])
            ? ['text' => $policy['sign_in_description'], 'lang' => (string) $policy['sign_in_description_lang']] : null),
        // Public, so the sign-in page can explain a maintenance lockdown.
        'lockdown' => (static function (array $status): array {
            return ['enabled' => $status['enabled'], 'message' => $status['enabled'] ? $status['message'] : null];
        })((new LockdownService($pdo))->status()),
        'web_push' => [
            'enabled' => $config->webPushEnabled(),
            'vapid_public_key' => $config->webPushEnabled() ? $config->webPushVapidPublicKey : null,
        ],
        'security' => [
            'privileged_step_up' => $user === null
                ? [
                    'active' => false,
                    'method' => null,
                    'verified_at' => null,
                    'expires_at' => null,
                    'max_age_seconds' => $config->privilegedStepUpMaxAgeSeconds,
                ]
                : SessionManager::privilegedStepUpStatus($user, $config),
        ],
        // Which Stewarding pages this member may use, by the rules their APIs enforce (#456).
        // Null for guests and signed-out visitors, who get no query.
        'stewarding' => $user === null ? null : StewardAccess::forUser($pdo, $config, $user),
        'privacy' => [
            'direct_messages' => [
                'end_to_end_encrypted' => false,
                'admin_inspection_enabled' => $config->directMessageInspectionEnabled,
                'admin_inspection_role' => $config->directMessageInspectionRole,
                'retention' => $dmRetentionDays === 0
                    ? 'permanently'
                    : sprintf('for up to %d days', $dmRetentionDays),
                'retention_days' => $dmRetentionDays,
            ],
            'message_revisions' => $metadata->messageRevisionPolicy(),
        ],
    ]);
});
