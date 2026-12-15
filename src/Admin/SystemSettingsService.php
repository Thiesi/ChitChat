<?php

declare(strict_types=1);
namespace ChitChat\Admin;

use ChitChat\Audit\AuditLogger;
use ChitChat\Auth\AuthenticatedUser;
use ChitChat\Auth\GuestService;
use ChitChat\Config;
use ChitChat\Http\ApiException;
use ChitChat\SearchEngines\SearchEngines;
use PDO;
use RuntimeException;
use Throwable;

final class SystemSettingsService
{
    private readonly AuditLogger $audit;

    /**
     * @param ?Config $config for the MAINTENANCE_MAX_AGE_HOURS fallback (26 without one)
     * @param ?string $androidStoreUrl ChitChat for Android's store URL (#417); tests pass one
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly ?Config $config = null,
        private readonly ?string $androidStoreUrl = AndroidAppPromotion::STORE_URL,
    ) {
        $this->audit = new AuditLogger($pdo);
    }

    /** @return array<string, bool|int|string|null|list<string>> */
    public function get(AuthenticatedUser $actor): array
    {
        $this->requireSuperAdministrator($actor);
        return $this->load();
    }

    /**
     * @param ?list<mixed> $searchEngineExtraPaths
     * @return array<string, bool|int|string|null|list<string>>
     */
    public function update(
        AuthenticatedUser $actor,
        bool $registrationEnabled,
        bool $mfaRequiredForAdminRoles,
        int $roomMessageRetentionDays,
        int $directMessageRetentionDays,
        int $auditRetentionDays,
        int $deletedAttachmentRetentionDays,
        int $orphanAttachmentGraceHours,
        int $realtimeEventRetentionHours,
        int $loginAttemptRetentionDays,
        string $ipAddress,
        ?int $deletedRoomGraceDays = null,
        ?bool $guestAccessEnabled = null,
        ?int $usernameReservationDays = null,
        ?int $backupMaxAgeHours = null,
        // false leaves it unchanged; null clears the setting so MAINTENANCE_MAX_AGE_HOURS applies again (#312).
        int|false|null $maintenanceMaxAgeHours = false,
        // null leaves it unchanged (#417).
        ?bool $androidAppPromotion = null,
        // null leaves it unchanged (#496).
        ?bool $uploadsNeedTrust = null,
        // 'index' or 'keep_out'; null leaves it unchanged. There is no way back to "not chosen" (#504).
        ?string $searchEngines = null,
        // The additional public pages for the sitemap; null leaves them unchanged (#504).
        ?array $searchEngineExtraPaths = null,
    ): array {
        $this->requireSuperAdministrator($actor);
        $this->validateDays('room_message_retention_days', $roomMessageRetentionDays, true);
        $this->validateDays('direct_message_retention_days', $directMessageRetentionDays, true);
        $this->validateDays('audit_retention_days', $auditRetentionDays, true);
        $this->validateDays('deleted_attachment_retention_days', $deletedAttachmentRetentionDays, true);
        $this->validateRange('orphan_attachment_grace_hours', $orphanAttachmentGraceHours, 1, 720);
        $this->validateRange('realtime_event_retention_hours', $realtimeEventRetentionHours, 1, 8760);
        $this->validateRange('login_attempt_retention_days', $loginAttemptRetentionDays, 1, 3650);
        if ($deletedRoomGraceDays !== null) {
            $this->validateDays('deleted_room_grace_days', $deletedRoomGraceDays, true);
        }
        if ($usernameReservationDays !== null) {
            $this->validateDays('username_reservation_days', $usernameReservationDays, true);
        }
        if ($backupMaxAgeHours !== null) {
            $this->validateRange('backup_max_age_hours', $backupMaxAgeHours, 0, 720);
        }
        if (is_int($maintenanceMaxAgeHours)) {
            $this->validateRange('maintenance_max_age_hours', $maintenanceMaxAgeHours, MaintenanceMaxAge::MINIMUM, MaintenanceMaxAge::MAXIMUM);
        }
        if ($searchEngines !== null && !in_array($searchEngines, SearchEngines::MODES, true)) {
            throw new ApiException(422, 'validation_error', 'search_engines must be index or keep_out.');
        }
        // Indexing needs absolute addresses for the sitemap and canonical links (#504).
        if ($searchEngines === SearchEngines::INDEX && !$this->indexingAvailable()) {
            throw new ApiException(422, 'app_origin_required', 'Set APP_ORIGIN on the server before letting search engines index the public pages.');
        }
        if ($searchEngineExtraPaths !== null) {
            $searchEngineExtraPaths = SearchEngines::normalizeExtraPaths($searchEngineExtraPaths);
        }
        // Until the Play listing is public there's nothing to point to (#417); switching it off is always allowed.
        if ($androidAppPromotion === true && !AndroidAppPromotion::available($this->androidStoreUrl)) {
            throw new ApiException(409, 'android_app_unavailable', 'ChitChat for Android is not on Google Play yet.');
        }

        $this->pdo->beginTransaction();
        try {
            $lock = $this->pdo->query('SELECT id FROM system_settings WHERE id = 1 FOR UPDATE');
            if ($lock === false || $lock->fetchColumn() === false) {
                throw new RuntimeException('Unable to lock system settings.');
            }
            $old = $this->load();
            if ($mfaRequiredForAdminRoles && !$old['mfa_required_for_admin_roles']) {
                $this->assertEveryAdministratorHasMfa();
            }
            $statement = $this->pdo->prepare(<<<'SQL'
UPDATE system_settings
SET registration_enabled = :registration_enabled,
    mfa_required_for_admin_roles = :mfa_required_for_admin_roles,
    room_message_retention_days = :room_message_retention_days,
    direct_message_retention_days = :direct_message_retention_days,
    audit_retention_days = :audit_retention_days,
    deleted_attachment_retention_days = :deleted_attachment_retention_days,
    orphan_attachment_grace_hours = :orphan_attachment_grace_hours,
    realtime_event_retention_hours = :realtime_event_retention_hours,
    login_attempt_retention_days = :login_attempt_retention_days,
    deleted_room_grace_days = COALESCE(CAST(:deleted_room_grace_days AS integer), deleted_room_grace_days),
    guest_access_enabled = COALESCE(CAST(:guest_access_enabled AS boolean), guest_access_enabled),
    username_reservation_days = COALESCE(CAST(:username_reservation_days AS integer), username_reservation_days),
    backup_max_age_hours = COALESCE(CAST(:backup_max_age_hours AS integer), backup_max_age_hours),
    maintenance_max_age_hours = CASE WHEN CAST(:maintenance_max_age_keep AS boolean) THEN maintenance_max_age_hours
        ELSE CAST(:maintenance_max_age_hours AS integer) END,
    android_app_promotion = COALESCE(CAST(:android_app_promotion AS boolean), android_app_promotion),
    uploads_need_trust = COALESCE(CAST(:uploads_need_trust AS boolean), uploads_need_trust),
    search_engines = COALESCE(CAST(:search_engines AS text), search_engines),
    search_engine_extra_paths = CASE WHEN CAST(:search_engine_extra_paths_keep AS boolean) THEN search_engine_extra_paths
        ELSE ARRAY(SELECT json_array_elements_text(CAST(:search_engine_extra_paths AS json))) END,
    updated_at = NOW()
WHERE id = 1
SQL);
            if ($statement === false) {
                throw new RuntimeException('Unable to prepare system-settings update.');
            }
            $statement->bindValue(':registration_enabled', $registrationEnabled, PDO::PARAM_BOOL);
            $statement->bindValue(':mfa_required_for_admin_roles', $mfaRequiredForAdminRoles, PDO::PARAM_BOOL);
            $statement->bindValue(':room_message_retention_days', $roomMessageRetentionDays, PDO::PARAM_INT);
            $statement->bindValue(':direct_message_retention_days', $directMessageRetentionDays, PDO::PARAM_INT);
            $statement->bindValue(':audit_retention_days', $auditRetentionDays, PDO::PARAM_INT);
            $statement->bindValue(':deleted_attachment_retention_days', $deletedAttachmentRetentionDays, PDO::PARAM_INT);
            $statement->bindValue(':orphan_attachment_grace_hours', $orphanAttachmentGraceHours, PDO::PARAM_INT);
            $statement->bindValue(':realtime_event_retention_hours', $realtimeEventRetentionHours, PDO::PARAM_INT);
            $statement->bindValue(':login_attempt_retention_days', $loginAttemptRetentionDays, PDO::PARAM_INT);
            $statement->bindValue(
                ':deleted_room_grace_days',
                $deletedRoomGraceDays,
                $deletedRoomGraceDays === null ? PDO::PARAM_NULL : PDO::PARAM_INT,
            );
            $statement->bindValue(
                ':guest_access_enabled',
                $guestAccessEnabled,
                $guestAccessEnabled === null ? PDO::PARAM_NULL : PDO::PARAM_BOOL,
            );
            $statement->bindValue(
                ':username_reservation_days',
                $usernameReservationDays,
                $usernameReservationDays === null ? PDO::PARAM_NULL : PDO::PARAM_INT,
            );
            $statement->bindValue(
                ':backup_max_age_hours',
                $backupMaxAgeHours,
                $backupMaxAgeHours === null ? PDO::PARAM_NULL : PDO::PARAM_INT,
            );
            $statement->bindValue(':maintenance_max_age_keep', $maintenanceMaxAgeHours === false, PDO::PARAM_BOOL);
            $statement->bindValue(
                ':maintenance_max_age_hours',
                is_int($maintenanceMaxAgeHours) ? $maintenanceMaxAgeHours : null,
                is_int($maintenanceMaxAgeHours) ? PDO::PARAM_INT : PDO::PARAM_NULL,
            );
            $statement->bindValue(
                ':android_app_promotion',
                $androidAppPromotion,
                $androidAppPromotion === null ? PDO::PARAM_NULL : PDO::PARAM_BOOL,
            );
            $statement->bindValue(
                ':uploads_need_trust',
                $uploadsNeedTrust,
                $uploadsNeedTrust === null ? PDO::PARAM_NULL : PDO::PARAM_BOOL,
            );
            $statement->bindValue(':search_engines', $searchEngines, $searchEngines === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $statement->bindValue(':search_engine_extra_paths_keep', $searchEngineExtraPaths === null, PDO::PARAM_BOOL);
            // A JSON list, unpacked by PostgreSQL: each path is one element, whatever it contains.
            $statement->bindValue(':search_engine_extra_paths', json_encode($searchEngineExtraPaths ?? [], JSON_THROW_ON_ERROR));
            $statement->execute();
            $new = $this->load();
            // Switching on decides every undecided member account; either way every connection
            // re-reads its upload permission (#496).
            if ($old['uploads_need_trust'] !== $new['uploads_need_trust']) {
                (new \ChitChat\Upload\UploadTrustService($this->pdo))->settingSwitched((bool) $new['uploads_need_trust'], $actor, $ipAddress);
            }
            // Switching guest access off ends every guest at once.
            if ($old['guest_access_enabled'] && !$new['guest_access_enabled']) {
                (new GuestService($this->pdo))->endAll($actor);
            }
            $this->audit->log(
                actorUserId: $actor->id,
                action: 'system.settings_updated',
                subjectType: 'system_settings',
                subjectId: '1',
                metadata: ['old' => $old, 'new' => $new],
                ipAddress: $ipAddress,
            );
            $this->pdo->commit();
            return $new;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @return array<string, bool|int|string|null|list<string>> */
    private function load(): array
    {
        $statement = $this->pdo->query(<<<'SQL'
SELECT registration_enabled::int,
       mfa_required_for_admin_roles::int,
       room_message_retention_days,
       direct_message_retention_days,
       audit_retention_days,
       deleted_attachment_retention_days,
       orphan_attachment_grace_hours,
       realtime_event_retention_hours,
       login_attempt_retention_days,
       deleted_room_grace_days,
       guest_access_enabled::int,
       username_reservation_days,
       backup_max_age_hours,
       maintenance_max_age_hours,
       android_app_promotion::int,
       uploads_need_trust::int,
       search_engines,
       search_engine_extra_paths,
       updated_at
FROM system_settings
WHERE id = 1
SQL);
        if ($statement === false) {
            throw new RuntimeException('Unable to query system settings.');
        }
        $row = $statement->fetch();
        if (!is_array($row)) {
            throw new RuntimeException('System settings are missing.');
        }
        $maintenance = MaintenanceMaxAge::resolve(
            $row['maintenance_max_age_hours'] === null ? null : (int) $row['maintenance_max_age_hours'],
            $this->config,
        );
        return [
            'registration_enabled' => (int) $row['registration_enabled'] === 1,
            'mfa_required_for_admin_roles' => (int) $row['mfa_required_for_admin_roles'] === 1,
            'room_message_retention_days' => (int) $row['room_message_retention_days'],
            'direct_message_retention_days' => (int) $row['direct_message_retention_days'],
            'audit_retention_days' => (int) $row['audit_retention_days'],
            'deleted_attachment_retention_days' => (int) $row['deleted_attachment_retention_days'],
            'orphan_attachment_grace_hours' => (int) $row['orphan_attachment_grace_hours'],
            'realtime_event_retention_hours' => (int) $row['realtime_event_retention_hours'],
            'login_attempt_retention_days' => (int) $row['login_attempt_retention_days'],
            'deleted_room_grace_days' => (int) $row['deleted_room_grace_days'],
            'guest_access_enabled' => (int) $row['guest_access_enabled'] === 1,
            // How long a name a moderator removed stays unclaimable after the new name is chosen (#164).
            'username_reservation_days' => (int) $row['username_reservation_days'],
            // How old the newest successful backup may be before System status calls it overdue; 0 = off (#310).
            'backup_max_age_hours' => (int) $row['backup_max_age_hours'],
            // The effective maintenance max age, and whether it is the saved setting or the
            // MAINTENANCE_MAX_AGE_HOURS fallback (#312).
            'maintenance_max_age_hours' => $maintenance['hours'],
            'maintenance_max_age_source' => $maintenance['source'],
            // Whether to point members to ChitChat for Android (#417). The saved choice: it has no
            // effect until AndroidAppPromotion::STORE_URL is set, which android_app_available says.
            'android_app_promotion' => (int) $row['android_app_promotion'] === 1,
            'android_app_available' => AndroidAppPromotion::available($this->androidStoreUrl),
            // Only trusted accounts may upload attachments or a profile picture (#496).
            'uploads_need_trust' => (int) $row['uploads_need_trust'] === 1,
            // Whether search engines may index the public pages (#504): 'index', 'keep_out', or
            // null while nobody has chosen. Indexing needs APP_ORIGIN (search_engines_index_available).
            'search_engines' => in_array($row['search_engines'], SearchEngines::MODES, true) ? (string) $row['search_engines'] : null,
            'search_engine_extra_paths' => SearchEngines::parseTextArray($row['search_engine_extra_paths']),
            'search_engines_index_available' => $this->indexingAvailable(),
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    private function indexingAvailable(): bool
    {
        return $this->config !== null && $this->config->applicationOrigin !== '';
    }

    private function assertEveryAdministratorHasMfa(): void
    {
        $statement = $this->pdo->query(<<<'SQL'
SELECT COUNT(DISTINCT u.id)
FROM users u
JOIN user_roles ur ON ur.user_id = u.id
WHERE u.account_state = 'active'
  AND ur.role IN ('super_admin', 'admin', 'chat_admin', 'global_moderator')
  AND NOT (
      has_complete_mfa(u.id)
      AND EXISTS (SELECT 1 FROM mfa_recovery_codes rc WHERE rc.user_id = u.id AND rc.used_at IS NULL)
  )
SQL);
        if ($statement === false) {
            throw new RuntimeException('Unable to validate administrative MFA enrollment.');
        }
        $missing = (int) $statement->fetchColumn();
        if ($missing > 0) {
            throw new ApiException(
                409,
                'administrators_missing_mfa',
                sprintf('%d active administrative account(s) must enroll a passkey or authenticator and retain a recovery code before this policy can be enabled.', $missing),
            );
        }
    }

    private function requireSuperAdministrator(AuthenticatedUser $actor): void
    {
        if (!StewardAccess::operationalSettings($actor)) {
            throw new ApiException(403, 'forbidden', 'System settings require Super-Administrator access.');
        }
    }

    private function validateDays(string $name, int $value, bool $allowZero): void
    {
        $this->validateRange($name, $value, $allowZero ? 0 : 1, 3650);
    }

    private function validateRange(string $name, int $value, int $minimum, int $maximum): void
    {
        if ($value < $minimum || $value > $maximum) {
            throw new ApiException(400, 'validation_error', sprintf('%s must be between %d and %d.', $name, $minimum, $maximum));
        }
    }
}
