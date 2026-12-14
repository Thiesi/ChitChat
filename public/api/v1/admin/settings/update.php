<?php

declare(strict_types=1);

use ChitChat\Admin\SystemSettingsService;
use ChitChat\Auth\SessionManager;
use ChitChat\Auth\UserRepository;
use ChitChat\Database;
use ChitChat\Http\ApiException;
use ChitChat\Http\ApiResult;
use ChitChat\Http\Endpoint;
use ChitChat\Http\Request;
use ChitChat\SearchEngines\SearchEngines;

/** @var ChitChat\Config $config */
$config = require dirname(__DIR__, 5) . '/bootstrap/http.php';

Endpoint::run($config, static function () use ($config): ApiResult {
    Request::requireMethod('POST');
    SessionManager::requireCsrf(Request::csrfHeader());
    $payload = Request::json();
    $pdo = Database::connect($config);
    $actor = SessionManager::requireUser(new UserRepository($pdo));
    if (!$actor->hasRole('super_admin')) {
        throw new ApiException(403, 'forbidden', 'Operational settings require Super-Administrator access.');
    }
    SessionManager::requirePrivilegedStepUp($actor, $config);
    $requireMfa = Request::boolean($payload, 'mfa_required_for_admin_roles');
    if ($requireMfa && !$config->webauthnEnabled()) {
        throw new ApiException(
            409,
            'webauthn_not_configured',
            'Configure WEBAUTHN_RP_ID and WEBAUTHN_ORIGIN before requiring MFA for administrative roles.',
        );
    }

    $maintenanceMaxAge = false;
    if (array_key_exists('maintenance_max_age_hours', $payload)) {
        // null clears the setting: MAINTENANCE_MAX_AGE_HOURS applies again (#312).
        $maintenanceMaxAge = $payload['maintenance_max_age_hours'] === null ? null : Request::integer($payload, 'maintenance_max_age_hours');
    }
    $settings = (new SystemSettingsService($pdo, $config))->update(
        actor: $actor,
        registrationEnabled: Request::boolean($payload, 'registration_enabled'),
        mfaRequiredForAdminRoles: $requireMfa,
        roomMessageRetentionDays: Request::integer($payload, 'room_message_retention_days'),
        directMessageRetentionDays: Request::integer($payload, 'direct_message_retention_days'),
        auditRetentionDays: Request::integer($payload, 'audit_retention_days'),
        deletedAttachmentRetentionDays: Request::integer($payload, 'deleted_attachment_retention_days'),
        orphanAttachmentGraceHours: Request::integer($payload, 'orphan_attachment_grace_hours'),
        realtimeEventRetentionHours: Request::integer($payload, 'realtime_event_retention_hours'),
        loginAttemptRetentionDays: Request::integer($payload, 'login_attempt_retention_days'),
        ipAddress: Request::clientIp(),
        deletedRoomGraceDays: Request::optionalInteger($payload, 'deleted_room_grace_days'),
        guestAccessEnabled: array_key_exists('guest_access_enabled', $payload) ? Request::boolean($payload, 'guest_access_enabled') : null,
        usernameReservationDays: Request::optionalInteger($payload, 'username_reservation_days'),
        backupMaxAgeHours: Request::optionalInteger($payload, 'backup_max_age_hours'),
        maintenanceMaxAgeHours: $maintenanceMaxAge,
        androidAppPromotion: array_key_exists('android_app_promotion', $payload) ? Request::boolean($payload, 'android_app_promotion') : null,
        uploadsNeedTrust: array_key_exists('uploads_need_trust', $payload) ? Request::boolean($payload, 'uploads_need_trust') : null,
        searchEngines: Request::optionalString($payload, 'search_engines'),
        searchEngineExtraPaths: SearchEngines::extraPathsFromPayload($payload),
    );

    return ApiResult::ok(['settings' => $settings]);
});
