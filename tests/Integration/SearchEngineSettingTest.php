<?php

declare(strict_types=1);

namespace ChitChat\Tests\Integration;

use ChitChat\Admin\SystemSettingsService;
use ChitChat\Auth\AuthService;
use ChitChat\Auth\AuthenticatedUser;
use ChitChat\Http\ApiException;
use ChitChat\SearchEngines\SearchEngines;

/** The search-engine setting (#504): its defaults, validation, audit, and APP_ORIGIN. */
final class SearchEngineSettingTest extends DatabaseTestCase
{
    public function testANewInstallationStartsKeptOutAndAnExistingOneNotChosen(): void
    {
        // A new installation, no accounts yet.
        $this->replayMigration(function (): void {
            self::assertSame(['keep_out', '{}'], $this->stored());
        });

        // An installation with accounts keeps its public pages as they were.
        (new AuthService($this->pdo, $this->config))->register('Root', 'a very secure password', '127.0.0.1');
        $this->replayMigration(function (): void {
            self::assertSame([null, '{}'], $this->stored());
        });
    }

    public function testSuperAdministratorChoosesAndItIsAuditedWithNoWayBackToNotChosen(): void
    {
        $root = $this->root();
        $service = new SystemSettingsService($this->pdo, $this->configWith(['applicationOrigin' => 'https://chat.example.org']));
        $settings = $service->get($root);
        self::assertNull($settings['search_engines']);
        self::assertSame([], $settings['search_engine_extra_paths']);
        self::assertTrue($settings['search_engines_index_available']);

        // Leaving both out changes nothing.
        self::assertNull($this->update($service, $root)['search_engines']);

        $updated = $this->update($service, $root, 'index', ['/app/privacy', ' ', '/app/delete-account', '/app/privacy']);
        self::assertSame('index', $updated['search_engines']);
        self::assertSame(['/app/privacy', '/app/delete-account'], $updated['search_engine_extra_paths']);
        $metadata = json_decode((string) $this->pdo->query(
            "SELECT metadata_json::text FROM audit_log WHERE action = 'system.settings_updated' ORDER BY id DESC LIMIT 1",
        )?->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($metadata);
        self::assertSame([null, 'index'], [$metadata['old']['search_engines'], $metadata['new']['search_engines']]);
        self::assertSame(['/app/privacy', '/app/delete-account'], $metadata['new']['search_engine_extra_paths']);

        // Omitted paths stay; an empty list clears them; the mode can't go back to not chosen.
        self::assertSame(['/app/privacy', '/app/delete-account'], $this->update($service, $root, 'keep_out')['search_engine_extra_paths']);
        self::assertSame([], $this->update($service, $root, null, [])['search_engine_extra_paths']);
        self::assertSame('keep_out', $this->stored()[0]);
        foreach (['', 'none', 'INDEX'] as $invalid) {
            $this->assertRefused(fn () => $this->update($service, $root, $invalid), 422, 'validation_error');
        }
    }

    public function testEachPathIsOneElementInTheDatabase(): void
    {
        $root = $this->root();
        $service = new SystemSettingsService($this->pdo, $this->configWith(['applicationOrigin' => 'https://chat.example.org']));
        $paths = ['/user@home', '/x;y=1', "/it's(1)", '/a+b!&c'];
        self::assertSame($paths, $this->update($service, $root, 'index', $paths)['search_engine_extra_paths']);
        self::assertSame(4, (int) $this->pdo->query('SELECT cardinality(search_engine_extra_paths) FROM system_settings WHERE id = 1')?->fetchColumn());
        SearchEngines::forget();
        self::assertSame($paths, SearchEngines::settings($this->config)['extra_paths']);
        SearchEngines::forget();

        // A comma can't split one entry into several: it's refused, and nothing changes.
        $this->assertRefused(fn () => $this->update($service, $root, null, ['/a,@evil.example']), 422, 'validation_error');
        $this->assertRefused(fn () => $this->update($service, $root, null, ['/a,/account.php,/b']), 422, 'validation_error');
        self::assertSame(4, (int) $this->pdo->query('SELECT cardinality(search_engine_extra_paths) FROM system_settings WHERE id = 1')?->fetchColumn());
    }

    public function testRefusedChangesWriteNothing(): void
    {
        $root = $this->root();
        $service = new SystemSettingsService($this->pdo, $this->configWith(['applicationOrigin' => 'https://chat.example.org']));
        $this->assertRefused(fn () => $this->update($service, $root, 'index', ['https://elsewhere.example/']), 422, 'validation_error');
        $this->assertRefused(fn () => $this->update($service, $root, 'index', array_map(static fn (int $i): string => '/p' . $i, range(1, 11))), 422, 'validation_error');
        self::assertSame([null, '{}'], $this->stored());
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'system.settings_updated'")?->fetchColumn());

        // Only Super-Administrators.
        $admin = (new AuthService($this->pdo, $this->config))->register('Admin', 'another secure password', '127.0.0.2');
        $this->pdo->exec("INSERT INTO user_roles (user_id, role) VALUES ({$admin->id}, 'admin')");
        $this->assertRefused(fn () => $this->update($service, $this->reload($admin), 'keep_out'), 403, 'forbidden');
    }

    public function testIndexingNeedsAppOriginAndBehavesAsKeptOutWithoutIt(): void
    {
        $root = $this->root();
        $withoutOrigin = $this->configWith(['applicationOrigin' => '']);
        $service = new SystemSettingsService($this->pdo, $withoutOrigin);
        self::assertFalse($service->get($root)['search_engines_index_available']);
        $this->assertRefused(fn () => $this->update($service, $root, 'index'), 422, 'app_origin_required');
        self::assertSame('keep_out', $this->update($service, $root, 'keep_out')['search_engines']);

        // Saved while APP_ORIGIN was set, then removed: kept out, never half-indexed.
        $this->pdo->exec("UPDATE system_settings SET search_engines = 'index' WHERE id = 1");
        SearchEngines::forget();
        self::assertSame('index', SearchEngines::settings($withoutOrigin)['mode']);
        self::assertSame('keep_out', SearchEngines::effectiveMode($withoutOrigin, 'index'));
        self::assertSame('index', SearchEngines::effectiveMode($this->configWith(['applicationOrigin' => 'https://chat.example.org']), 'index'));
        self::assertNull(SearchEngines::effectiveMode($withoutOrigin, null));
        self::assertNull(SearchEngines::canonicalUrl($withoutOrigin, '/'));
        SearchEngines::forget();
    }

    private function root(): AuthenticatedUser
    {
        return (new AuthService($this->pdo, $this->config))->register('Root', 'a very secure password', '127.0.0.1');
    }

    private function reload(AuthenticatedUser $user): AuthenticatedUser
    {
        $fresh = (new \ChitChat\Auth\UserRepository($this->pdo))->findAuthenticatedById($user->id);
        self::assertNotNull($fresh);

        return $fresh;
    }

    /**
     * @param ?list<mixed> $paths
     * @return array<string, mixed>
     */
    private function update(SystemSettingsService $service, AuthenticatedUser $actor, ?string $mode = null, ?array $paths = null): array
    {
        $current = $service->get($actor);

        return $service->update(
            actor: $actor,
            registrationEnabled: (bool) $current['registration_enabled'],
            mfaRequiredForAdminRoles: (bool) $current['mfa_required_for_admin_roles'],
            roomMessageRetentionDays: (int) $current['room_message_retention_days'],
            directMessageRetentionDays: (int) $current['direct_message_retention_days'],
            auditRetentionDays: (int) $current['audit_retention_days'],
            deletedAttachmentRetentionDays: (int) $current['deleted_attachment_retention_days'],
            orphanAttachmentGraceHours: (int) $current['orphan_attachment_grace_hours'],
            realtimeEventRetentionHours: (int) $current['realtime_event_retention_hours'],
            loginAttemptRetentionDays: (int) $current['login_attempt_retention_days'],
            ipAddress: '127.0.0.1',
            searchEngines: $mode,
            searchEngineExtraPaths: $paths,
        );
    }

    private function assertRefused(callable $change, int $status, string $code): void
    {
        try {
            $change();
            self::fail('Expected ' . $code . '.');
        } catch (ApiException $exception) {
            self::assertSame([$status, $code], [$exception->status, $exception->errorCode]);
        }
    }

    /** @return array{0: ?string, 1: string} */
    private function stored(): array
    {
        $row = $this->pdo->query('SELECT search_engines, search_engine_extra_paths::text AS paths FROM system_settings WHERE id = 1')?->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return [$row['search_engines'] === null ? null : (string) $row['search_engines'], (string) $row['paths']];
    }

    /** Undoes 0069 inside a transaction, runs it again on the current rows, checks, and rolls back. */
    private function replayMigration(callable $check): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('ALTER TABLE system_settings DROP COLUMN search_engines, DROP COLUMN search_engine_extra_paths');
            $this->pdo->exec((string) file_get_contents(dirname(__DIR__, 2) . '/migrations/0069_search_engines.sql'));
            $check();
        } finally {
            $this->pdo->rollBack();
        }
    }
}
