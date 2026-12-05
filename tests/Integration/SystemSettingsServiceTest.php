<?php

declare(strict_types=1);

namespace ChitChat\Tests\Integration;

use ChitChat\Admin\SystemSettingsService;
use ChitChat\Auth\AuthService;
use ChitChat\Auth\UserRepository;
use ChitChat\Http\ApiException;

final class SystemSettingsServiceTest extends DatabaseTestCase
{
    public function testSuperAdministratorCanUpdateAuditedOperationalPolicy(): void
    {
        $auth = new AuthService($this->pdo, $this->config);
        $root = $auth->register('Root', 'a very secure password', '127.0.0.1');
        $service = new SystemSettingsService($this->pdo);

        $defaults = $service->get($root);
        self::assertTrue($defaults['registration_enabled']);
        self::assertFalse($defaults['mfa_required_for_admin_roles']);
        self::assertSame(0, $defaults['room_message_retention_days']);
        self::assertSame(30, $defaults['deleted_attachment_retention_days']);

        $updated = $service->update(
            actor: $root,
            registrationEnabled: false,
            mfaRequiredForAdminRoles: false,
            roomMessageRetentionDays: 90,
            directMessageRetentionDays: 180,
            auditRetentionDays: 365,
            deletedAttachmentRetentionDays: 14,
            orphanAttachmentGraceHours: 48,
            realtimeEventRetentionHours: 72,
            loginAttemptRetentionDays: 60,
            ipAddress: '127.0.0.1',
        );

        self::assertFalse($updated['registration_enabled']);
        self::assertFalse($updated['mfa_required_for_admin_roles']);
        self::assertSame(90, $updated['room_message_retention_days']);
        self::assertSame(180, $updated['direct_message_retention_days']);
        self::assertSame(
            'system.settings_updated',
            $this->pdo->query('SELECT action FROM audit_log ORDER BY id DESC LIMIT 1')->fetchColumn(),
        );
        $metadata = $this->pdo->query(
            'SELECT metadata_json::text FROM audit_log ORDER BY id DESC LIMIT 1',
        )->fetchColumn();
        self::assertIsString($metadata);
        self::assertStringContainsString('room_message_retention_days', $metadata);

        try {
            $auth->register('Blocked', 'another secure password', '127.0.0.2');
            self::fail('Expected registration to be disabled.');
        } catch (ApiException $exception) {
            self::assertSame('registration_disabled', $exception->errorCode);
        }
    }

    /**
     * #456 A2: Access and Data and maintenance save separately to the one endpoint. Each sends
     * the saved values for the required fields that aren't its own and leaves the optional
     * ones out, so neither save changes the other's settings; each is audited as before.
     */
    public function testAccessAndDataSavesLeaveEachOthersSettingsAlone(): void
    {
        $root = (new AuthService($this->pdo, $this->config))->register('Root', 'a very secure password', '127.0.0.1');
        $service = new SystemSettingsService($this->pdo);
        $service->update(
            actor: $root, registrationEnabled: true, mfaRequiredForAdminRoles: false,
            roomMessageRetentionDays: 90, directMessageRetentionDays: 180, auditRetentionDays: 365,
            deletedAttachmentRetentionDays: 14, orphanAttachmentGraceHours: 48, realtimeEventRetentionHours: 72,
            loginAttemptRetentionDays: 60, ipAddress: '127.0.0.1',
            deletedRoomGraceDays: 10, guestAccessEnabled: true, usernameReservationDays: 100,
        );
        $audits = fn (): int => (int) $this->pdo->query("SELECT count(*) FROM audit_log WHERE action = 'system.settings_updated'")->fetchColumn();
        $before = $audits();
        $data = ['room_message_retention_days', 'direct_message_retention_days', 'audit_retention_days',
            'deleted_attachment_retention_days', 'orphan_attachment_grace_hours', 'realtime_event_retention_hours',
            'login_attempt_retention_days', 'deleted_room_grace_days', 'username_reservation_days'];
        $saved = $service->get($root);

        // Saving Access: its own fields, the saved values for the rest, no optional data fields.
        $afterAccess = $service->update(
            actor: $root, registrationEnabled: false, mfaRequiredForAdminRoles: $saved['mfa_required_for_admin_roles'],
            roomMessageRetentionDays: $saved['room_message_retention_days'], directMessageRetentionDays: $saved['direct_message_retention_days'],
            auditRetentionDays: $saved['audit_retention_days'], deletedAttachmentRetentionDays: $saved['deleted_attachment_retention_days'],
            orphanAttachmentGraceHours: $saved['orphan_attachment_grace_hours'], realtimeEventRetentionHours: $saved['realtime_event_retention_hours'],
            loginAttemptRetentionDays: $saved['login_attempt_retention_days'], ipAddress: '127.0.0.1',
            guestAccessEnabled: true,
        );
        self::assertFalse($afterAccess['registration_enabled']);
        foreach ($data as $key) {
            self::assertSame($saved[$key], $afterAccess[$key], $key);
        }
        self::assertSame($before + 1, $audits());

        // Saving Data and maintenance: the saved access values, and no guest access or Android field.
        $afterData = $service->update(
            actor: $root, registrationEnabled: $afterAccess['registration_enabled'], mfaRequiredForAdminRoles: $afterAccess['mfa_required_for_admin_roles'],
            roomMessageRetentionDays: 30, directMessageRetentionDays: 30, auditRetentionDays: 30,
            deletedAttachmentRetentionDays: 7, orphanAttachmentGraceHours: 24, realtimeEventRetentionHours: 24,
            loginAttemptRetentionDays: 30, ipAddress: '127.0.0.1',
            deletedRoomGraceDays: 20, usernameReservationDays: 50,
        );
        self::assertSame(30, $afterData['room_message_retention_days']);
        self::assertSame(20, $afterData['deleted_room_grace_days']);
        foreach (['registration_enabled', 'mfa_required_for_admin_roles', 'guest_access_enabled', 'android_app_promotion'] as $key) {
            self::assertSame($afterAccess[$key], $afterData[$key], $key);
        }
        self::assertTrue($afterData['guest_access_enabled']);
        self::assertSame($before + 2, $audits());
    }

    public function testAdministrativeMfaPolicyRequiresExistingAdministratorsToEnroll(): void
    {
        $root = (new AuthService($this->pdo, $this->config))->register(
            'Root',
            'a very secure password',
            '127.0.0.1',
        );
        $service = new SystemSettingsService($this->pdo);

        try {
            $this->updateMfaPolicy($service, $root, true);
            self::fail('Expected administrative MFA enrollment validation.');
        } catch (ApiException $exception) {
            self::assertSame('administrators_missing_mfa', $exception->errorCode);
        }

        $this->pdo->exec(sprintf(
            "UPDATE users SET mfa_enabled_at = NOW(), webauthn_user_handle = decode(repeat('ab', 32), 'hex') WHERE id = %d",
            $root->id,
        ));
        $this->pdo->exec(sprintf(
            "INSERT INTO webauthn_credentials (user_id, credential_id, public_key_cose, algorithm, label) VALUES (%d, decode(repeat('01', 32), 'hex'), decode('a0', 'hex'), -7, 'Test key')",
            $root->id,
        ));
        $this->pdo->exec(sprintf(
            "INSERT INTO mfa_recovery_codes (user_id, code_hash) VALUES (%d, decode(repeat('cd', 32), 'hex'))",
            $root->id,
        ));

        $updated = $this->updateMfaPolicy($service, $root, true);
        self::assertTrue($updated['mfa_required_for_admin_roles']);
    }

    public function testAdministratorCannotChangeSystemPolicy(): void
    {
        $auth = new AuthService($this->pdo, $this->config);
        $root = $auth->register('Root', 'a very secure password', '127.0.0.1');
        $admin = $auth->register('Admin', 'another secure password', '127.0.0.2');
        $statement = $this->pdo->prepare("INSERT INTO user_roles (user_id, role) VALUES (:id, 'admin')");
        self::assertNotFalse($statement);
        $statement->execute(['id' => $admin->id]);
        $admin = (new UserRepository($this->pdo))->findAuthenticatedById($admin->id);
        self::assertNotNull($admin);
        self::assertTrue($root->hasRole('super_admin'));

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('Super-Administrator');
        (new SystemSettingsService($this->pdo))->get($admin);
    }

    public function testInvalidRetentionValueIsRejected(): void
    {
        $root = (new AuthService($this->pdo, $this->config))->register(
            'Root',
            'a very secure password',
            '127.0.0.1',
        );

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('room_message_retention_days');
        (new SystemSettingsService($this->pdo))->update(
            $root,
            true,
            false,
            3651,
            0,
            0,
            30,
            24,
            168,
            30,
            '127.0.0.1',
        );
    }

    /** @return array<string, bool|int|string> */
    private function updateMfaPolicy(
        SystemSettingsService $service,
        \ChitChat\Auth\AuthenticatedUser $root,
        bool $required,
    ): array {
        return $service->update(
            actor: $root,
            registrationEnabled: true,
            mfaRequiredForAdminRoles: $required,
            roomMessageRetentionDays: 0,
            directMessageRetentionDays: 0,
            auditRetentionDays: 0,
            deletedAttachmentRetentionDays: 30,
            orphanAttachmentGraceHours: 24,
            realtimeEventRetentionHours: 168,
            loginAttemptRetentionDays: 30,
            ipAddress: '127.0.0.1',
        );
    }
}
