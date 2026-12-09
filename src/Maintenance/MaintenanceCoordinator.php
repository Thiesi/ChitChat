<?php

declare(strict_types=1);

namespace ChitChat\Maintenance;

use ChitChat\Account\AccountClosureService;
use ChitChat\Auth\GuestService;
use ChitChat\Config;
use ChitChat\Observability\MaintenanceRunRepository;
use DateTimeImmutable;
use PDO;
use RuntimeException;
use Throwable;

final class MaintenanceCoordinator
{
    private readonly CleanupService $cleanup;
    private readonly AccountClosureService $closures;
    private readonly GuestService $guests;
    private readonly MaintenanceRunRepository $runs;

    public function __construct(
        private readonly PDO $pdo,
        private readonly Config $config,
    ) {
        $this->cleanup = new CleanupService($pdo, $config);
        $this->closures = new AccountClosureService($pdo, $config);
        $this->guests = new GuestService($pdo);
        $this->runs = new MaintenanceRunRepository($pdo);
    }

    /**
     * @param bool $confirmIdleLoginSweep record the operator's one-time confirmation of the idle-login
     *        sweep (#489) and run it; ignored in a dry run
     * @return array<string, int|bool>
     */
    public function run(bool $dryRun, bool $confirmIdleLoginSweep = false): array
    {
        $started = microtime(true);
        $runId = $this->runs->start($dryRun);

        try {
            $result = $this->cleanup->run($dryRun);
            $result['account_closures_finalized'] = $dryRun
                ? $this->closures->dueCount()
                : $this->closures->finalizeDue();
            // Guests that idled out or expired; their sessions already stopped working.
            $result['guests_ended'] = $dryRun ? $this->guests->expiredCount() : $this->guests->endExpired();
            $result['expired_guest_blocks'] = $this->guests->purgeExpiredBlocks($dryRun);
            $result['expired_sse_connections'] = $this->expiredSseConnections($dryRun);
            $result['expired_totp_enrollments'] = (new \ChitChat\Auth\Totp\TotpRepository($this->pdo))->cleanupExpired($dryRun);
            $result += (new \ChitChat\Auth\NativeAuth\NativeAuthRepository($this->pdo))->cleanup($dryRun);
            // Last of the cleanup steps, so a failure here can't skip closures, guests or the other cleanups.
            $result += $this->idleLogins($dryRun, $confirmIdleLoginSweep);
            $result['maintenance_run_rows'] = $this->oldMaintenanceRuns($dryRun, $runId);
            $durationMs = self::durationMs($started);
            $fileFailures = (int) ($result['file_removal_failures'] ?? 0);
            if ($fileFailures > 0) {
                $this->runs->warn(
                    $runId,
                    $result,
                    sprintf('%d attachment file removal operation(s) failed.', $fileFailures),
                    $durationMs,
                );
            } else {
                $this->runs->succeed($runId, $result, $durationMs);
            }

            return $result;
        } catch (Throwable $exception) {
            try {
                $this->runs->fail($runId, $exception->getMessage(), self::durationMs($started));
            } catch (Throwable $recordingFailure) {
                error_log($recordingFailure->__toString());
            }
            throw $exception;
        }
    }

    /**
     * Retiring idle logins deletes their push subscriptions. On an installation that existed before
     * #489 the first sweep removes those of logins long dead, which needs the owner's decision, so
     * the sweep stays a count until an operator confirms it once; a new installation starts confirmed.
     *
     * @return array{idle_login_sessions:int,idle_login_push_subscriptions:int,idle_login_sweep_confirmed:bool}
     */
    private function idleLogins(bool $dryRun, bool $confirm): array
    {
        $logins = new \ChitChat\Auth\LoginSessionRepository($this->pdo);
        $idleSeconds = $this->config->sessionIdleDays * 86_400;
        if ($confirm && !$dryRun) {
            // The confirmation and its audit entry, with the counts it was given for, commit together.
            $this->pdo->beginTransaction();
            try {
                $statement = $this->pdo->query(<<<'SQL'
UPDATE system_settings SET idle_login_sweep_confirmed_at = clock_timestamp()
WHERE id = 1 AND idle_login_sweep_confirmed_at IS NULL RETURNING 1
SQL);
                if ($statement === false) throw new RuntimeException('Unable to confirm the idle-login sweep.');
                if ($statement->fetchColumn() !== false) {
                    (new \ChitChat\Audit\AuditLogger($this->pdo))->log(null, 'maintenance.idle_login_sweep_confirmed',
                        'system', 'idle_login_sweep', $logins->idleCounts($idleSeconds) + ['source' => 'cli'], '127.0.0.1');
                }
                $this->pdo->commit();
            } catch (Throwable $exception) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $exception;
            }
        }
        $statement = $this->pdo->query('SELECT idle_login_sweep_confirmed_at IS NOT NULL FROM system_settings WHERE id = 1');
        if ($statement === false) throw new RuntimeException('Unable to read the idle-login sweep state.');
        $confirmed = in_array($statement->fetchColumn(), [true, 't', 1, '1'], true);
        $counts = $dryRun || !$confirmed ? $logins->idleCounts($idleSeconds) : $logins->sweepIdle($idleSeconds);
        return $counts + ['idle_login_sweep_confirmed' => $confirmed];
    }

    private function expiredSseConnections(bool $dryRun): int
    {
        if ($dryRun) {
            return $this->scalarCount('SELECT COUNT(*) FROM sse_connections WHERE lease_expires_at <= NOW()');
        }

        $statement = $this->pdo->prepare('DELETE FROM sse_connections WHERE lease_expires_at <= NOW()');
        if ($statement === false) {
            throw new RuntimeException('Unable to prepare expired SSE-connection cleanup.');
        }
        $statement->execute();

        return $statement->rowCount();
    }

    private function oldMaintenanceRuns(bool $dryRun, int $currentRunId): int
    {
        $cutoff = new DateTimeImmutable('-400 days');
        $sql = $dryRun
            ? 'SELECT COUNT(*) FROM maintenance_runs WHERE id <> :current_id AND started_at < :cutoff'
            : 'DELETE FROM maintenance_runs WHERE id <> :current_id AND started_at < :cutoff';
        $statement = $this->pdo->prepare($sql);
        if ($statement === false) {
            throw new RuntimeException('Unable to prepare old maintenance-run cleanup.');
        }
        $statement->execute([
            'current_id' => $currentRunId,
            'cutoff' => $cutoff->format(DATE_ATOM),
        ]);

        return $dryRun ? (int) $statement->fetchColumn() : $statement->rowCount();
    }

    private function scalarCount(string $sql): int
    {
        $statement = $this->pdo->query($sql);
        if ($statement === false) {
            throw new RuntimeException('Unable to execute operational cleanup count.');
        }

        return (int) $statement->fetchColumn();
    }

    private static function durationMs(float $started): int
    {
        return max(0, (int) round((microtime(true) - $started) * 1000));
    }
}
