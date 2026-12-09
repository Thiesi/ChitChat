<?php

declare(strict_types=1);

namespace ChitChat\Tests\Integration;

use ChitChat\Auth\AuthService;
use ChitChat\Auth\AuthenticatedUser;
use ChitChat\Auth\LoginSessionRepository;
use ChitChat\Maintenance\MaintenanceCoordinator;
use ChitChat\Tests\Support\PushFixtures;

/** The maintenance sweep of idle logins (#489), and its one-time confirmation. */
final class LoginIdleSweepTest extends DatabaseTestCase
{
    private AuthenticatedUser $member;

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
        $this->member = (new AuthService($this->pdo, $this->config))->register('Member', 'a very secure password', '127.0.0.1');
    }

    public function testTheSweepOnlyCountsUntilConfirmedThenRetiresIdleLoginsWithTheirPushSubscriptions(): void
    {
        // An installation that existed before #489: unconfirmed, and a long-dead login whose
        // migration backfill (365 days) still lets it through at request time.
        $this->pdo->exec('UPDATE system_settings SET idle_login_sweep_confirmed_at = NULL');
        $dead = $this->login('dead', subscribe: true);
        $live = $this->login('live', subscribe: true);
        $this->age($dead, "40 days", "325 days");
        $deadStamp = $this->column('idle_expires_at', $dead);

        $counts = ['idle_login_sessions' => 1, 'idle_login_push_subscriptions' => 1, 'idle_login_sweep_confirmed' => false];
        // A cron run, a dry run, and a dry run with the confirmation flag: counts only, nothing changes.
        self::assertSame($counts, $this->idlePart($this->maintenance()->run(false)));
        self::assertSame($counts, $this->idlePart($this->maintenance()->run(true)));
        self::assertSame($counts, $this->idlePart($this->maintenance()->run(true, true)));
        self::assertNull($this->column('revoked_at', $dead));
        self::assertSame($deadStamp, $this->column('idle_expires_at', $dead));
        self::assertSame(2, $this->subscriptions());
        self::assertSame(0, $this->audits());

        // The confirmed run records the confirmation with its counts, then sweeps.
        self::assertSame(['idle_login_sessions' => 1, 'idle_login_push_subscriptions' => 1, 'idle_login_sweep_confirmed' => true],
            $this->idlePart($this->maintenance()->run(false, true)));
        self::assertSame('idle', $this->column('revoked_reason', $dead));
        self::assertNull($this->column('revoked_at', $live));
        self::assertSame(1, $this->subscriptions());
        self::assertSame(1, $this->audits());
        $audit = json_decode((string) $this->pdo->query("SELECT metadata_json FROM audit_log WHERE action = 'maintenance.idle_login_sweep_confirmed'")->fetchColumn(), true);
        self::assertEquals(['idle_login_sessions' => 1, 'idle_login_push_subscriptions' => 1, 'source' => 'cli'], $audit);
        self::assertSame('authentication_required', (new LoginSessionRepository($this->pdo))->invalidReason(
            $this->member->id, $this->member->sessionVersion, $this->id($dead), $dead));
        // The live login was re-stamped with the current setting: last use plus 30 days plus grace.
        self::assertEqualsWithDelta(30 * 86_400 + LoginSessionRepository::IDLE_GRACE_SECONDS, $this->stampSeconds($live), 1);

        // From now on cron sweeps by itself, and confirming again changes nothing.
        $later = $this->login('later', subscribe: true);
        $this->age($later, '31 days', '0 days');
        self::assertSame(['idle_login_sessions' => 1, 'idle_login_push_subscriptions' => 1, 'idle_login_sweep_confirmed' => true],
            $this->idlePart($this->maintenance()->run(false)));
        self::assertSame(['idle_login_sessions' => 0, 'idle_login_push_subscriptions' => 0, 'idle_login_sweep_confirmed' => true],
            $this->idlePart($this->maintenance()->run(false, true)));
        self::assertSame(1, $this->audits());
    }

    public function testTheCurrentSettingAndTheGraceDecideAtTheNextSweep(): void
    {
        $justInside = $this->login('inside');
        $justOutside = $this->login('outside');
        $lowered = $this->login('lowered');
        $this->age($justInside, '30 days 2 minutes', '365 days');
        $this->age($justOutside, '30 days 6 minutes', '365 days');
        // Stamped for 30 days, but SESSION_IDLE_DAYS was lowered to 1 since.
        $this->age($lowered, '2 days', '28 days');

        self::assertSame(1, $this->idlePart($this->maintenance()->run(false))['idle_login_sessions']);
        self::assertNull($this->column('revoked_at', $justInside));
        self::assertSame('idle', $this->column('revoked_reason', $justOutside));
        self::assertNull($this->column('revoked_at', $lowered));

        $oneDay = $this->configWith(['sessionIdleDays' => 1]);
        self::assertSame(['idle_login_sessions' => 2, 'idle_login_push_subscriptions' => 0, 'idle_login_sweep_confirmed' => true],
            $this->idlePart((new MaintenanceCoordinator($this->pdo, $oneDay))->run(true)));
        self::assertSame(2, $this->idlePart((new MaintenanceCoordinator($this->pdo, $oneDay))->run(false))['idle_login_sessions']);
        self::assertSame('idle', $this->column('revoked_reason', $lowered));
        self::assertSame('idle', $this->column('revoked_reason', $justInside));
        // Retired rows are pruned after seven days as before.
        $this->pdo->exec("UPDATE login_sessions SET revoked_at = clock_timestamp() - interval '8 days'");
        self::assertSame(3, (new LoginSessionRepository($this->pdo))->prune());
    }

    public function testRaisingTheSettingNeverRevivesALoginThatHadAlreadyExpired(): void
    {
        // Refused at request time under the old setting (or the deploy-window default) ...
        $expired = $this->login('expired');
        $this->age($expired, '40 days', '-1 minute');
        $live = $this->login('live');
        $this->age($live, '40 days', '1 day');
        $year = $this->configWith(['sessionIdleDays' => 365]);
        // ... stays expired when the setting is raised: counted, retired, never re-stamped.
        self::assertSame(1, $this->idlePart((new MaintenanceCoordinator($this->pdo, $year))->run(true))['idle_login_sessions']);
        self::assertSame(1, $this->idlePart((new MaintenanceCoordinator($this->pdo, $year))->run(false))['idle_login_sessions']);
        self::assertSame('idle', $this->column('revoked_reason', $expired));
        self::assertNull($this->column('revoked_at', $live));
        self::assertEqualsWithDelta(365 * 86_400 + LoginSessionRepository::IDLE_GRACE_SECONDS, $this->stampSeconds($live), 1);
    }

    public function testTheMigrationBackfillsExistingLoginsAndConfirmsOnlyAFreshInstallation(): void
    {
        $revoked = $this->login('revoked');
        $old = $this->login('old', subscribe: true);
        $this->pdo->exec("UPDATE login_sessions SET last_seen_at = clock_timestamp() - interval '200 days' WHERE binding_hash = '{$old}'");
        $this->pdo->exec("UPDATE login_sessions SET revoked_at = clock_timestamp() WHERE binding_hash = '{$revoked}'");

        // Before 0067 on an installation with logins: nothing is confirmed, every login gets
        // last use + 365 days + grace, no reason is invented, and nothing is retired or deleted.
        $this->replayMigration(function (): void {
            self::assertNull($this->pdo->query('SELECT idle_login_sweep_confirmed_at FROM system_settings WHERE id = 1')->fetchColumn());
            self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM login_sessions
                WHERE idle_expires_at <> last_seen_at + interval '365 days 5 minutes' OR revoked_reason IS NOT NULL")->fetchColumn());
            self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM login_sessions WHERE revoked_at IS NOT NULL')->fetchColumn());
            self::assertSame(1, $this->subscriptions());

            // idle_expires_at is required, and a row written without it gets 30 days + grace from now.
            self::assertSame('NO', $this->pdo->query("SELECT is_nullable FROM information_schema.columns
                WHERE table_schema = current_schema() AND table_name = 'login_sessions' AND column_name = 'idle_expires_at'")->fetchColumn());
            $statement = $this->pdo->prepare("INSERT INTO login_sessions (id, user_id, session_version, binding_hash, client_hint)
                VALUES (:id, :user, :version, :hash, 'Fixture') RETURNING EXTRACT(EPOCH FROM idle_expires_at - clock_timestamp())");
            $statement->execute(['id' => str_repeat('d', 43), 'user' => $this->member->id,
                'version' => $this->member->sessionVersion, 'hash' => str_repeat('d', 64)]);
            self::assertEqualsWithDelta(30 * 86_400 + 300, (float) $statement->fetchColumn(), 5);

            // The replaced trigger records 'invalidated' on a version bump, keeps a legacy NULL
            // reason, and still deletes the account's push subscriptions.
            $this->pdo->exec("UPDATE users SET session_version = session_version + 1 WHERE id = {$this->member->id}");
            self::assertSame(['invalidated', 'invalidated', null], array_map(
                static fn (mixed $reason): ?string => $reason === null ? null : (string) $reason,
                $this->pdo->query("SELECT revoked_reason FROM login_sessions WHERE revoked_at IS NOT NULL
                    ORDER BY revoked_reason NULLS LAST")->fetchAll(\PDO::FETCH_COLUMN)));
            self::assertSame(0, $this->subscriptions());
        });

        // A fresh installation (no logins at all) starts confirmed.
        $this->pdo->exec('DELETE FROM login_sessions');
        $this->replayMigration(function (): void {
            self::assertNotFalse($this->pdo->query('SELECT 1 FROM system_settings WHERE id = 1 AND idle_login_sweep_confirmed_at IS NOT NULL')->fetchColumn());
        });
    }

    public function testTheCommandRefusesToConfirmTheSweepInADryRun(): void
    {
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/maintenance-cleanup', '--dry-run', '--confirm-idle-login-sweep'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2), getenv());
        self::assertIsResource($process);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(2, proc_close($process), $error);
        self::assertSame('', $out);
        self::assertStringContainsString('cannot be combined with --dry-run', $error);
    }

    public function testAnotherAccountsSweepNeverTouchesALiveLoginOrAnEarlierReason(): void
    {
        $other = (new AuthService($this->pdo, $this->config))->register('Other', 'different secure passphrase', '127.0.0.2');
        $revoked = $this->login('revoked');
        $this->age($revoked, '90 days', '0 days');
        $this->pdo->exec("UPDATE login_sessions SET revoked_at = clock_timestamp(), revoked_reason = 'revoked' WHERE binding_hash = '{$revoked}'");
        $otherLive = PushFixtures::login($this->pdo, $other, 'other-live');
        self::assertSame(0, $this->idlePart($this->maintenance()->run(false))['idle_login_sessions']);
        self::assertSame('revoked', $this->column('revoked_reason', $revoked));
        self::assertNull($this->column('revoked_at', $otherLive));
    }

    /**
     * Undoes 0067 inside a transaction, runs it again on the current rows, checks, and rolls back.
     * (The suite runs on a migrated database; DDL is transactional in PostgreSQL.)
     */
    private function replayMigration(callable $check): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('ALTER TABLE login_sessions DROP COLUMN idle_expires_at, DROP COLUMN revoked_reason');
            $this->pdo->exec('ALTER TABLE system_settings DROP COLUMN idle_login_sweep_confirmed_at');
            $this->pdo->exec((string) file_get_contents(dirname(__DIR__, 2) . '/migrations/0067_login_idle_expiry.sql'));
            $check();
        } finally {
            $this->pdo->rollBack();
        }
    }

    private function maintenance(): MaintenanceCoordinator
    {
        return new MaintenanceCoordinator($this->pdo, $this->config);
    }

    /** @param array<string,int|bool> $result
     * @return array<string,int|bool> */
    private function idlePart(array $result): array
    {
        return array_intersect_key($result, array_flip(['idle_login_sessions', 'idle_login_push_subscriptions', 'idle_login_sweep_confirmed']));
    }

    /** @return string the login's binding hash */
    private function login(string $seed, bool $subscribe = false): string
    {
        $hash = PushFixtures::login($this->pdo, $this->member, $seed);
        if ($subscribe) {
            PushFixtures::subscriptions($this->pdo)->subscribe($this->member, 'https://push.example/' . $seed,
                PushFixtures::key(), PushFixtures::auth(), null, $hash);
        }
        return $hash;
    }

    private function age(string $hash, string $unused, string $expiresIn): void
    {
        $this->pdo->exec("UPDATE login_sessions SET last_seen_at = clock_timestamp() - interval '{$unused}',
            idle_expires_at = clock_timestamp() + interval '{$expiresIn}' WHERE binding_hash = '{$hash}'");
    }

    private function id(string $hash): string
    {
        return (string) $this->column('id', $hash);
    }

    private function column(string $column, string $hash): mixed
    {
        return $this->pdo->query("SELECT {$column} FROM login_sessions WHERE binding_hash = '{$hash}'")->fetchColumn();
    }

    private function stampSeconds(string $hash): float
    {
        return (float) $this->pdo->query("SELECT EXTRACT(EPOCH FROM idle_expires_at - last_seen_at) FROM login_sessions WHERE binding_hash = '{$hash}'")->fetchColumn();
    }

    private function subscriptions(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM push_subscriptions')->fetchColumn();
    }

    private function audits(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'maintenance.idle_login_sweep_confirmed'")->fetchColumn();
    }
}
