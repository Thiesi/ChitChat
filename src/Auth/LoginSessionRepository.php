<?php

declare(strict_types=1);

namespace ChitChat\Auth;

use ChitChat\Audit\AuditLogger;
use ChitChat\Http\ApiException;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

/** Registered logins, not online presence. Account locks always precede login locks. */
final readonly class LoginSessionRepository
{
    public const MAXIMUM_SESSIONS = 50;

    /**
     * last_seen_at is written at most every five minutes, so an expiry stamp allows that much grace:
     * the registry never ends a login before SESSION_IDLE_DAYS of real disuse (#489).
     */
    public const IDLE_GRACE_SECONDS = 300;

    /** Accounts the sweep reads per query; each account then gets a transaction of its own. */
    private const SWEEP_BATCH = 100;

    public function __construct(private PDO $pdo) {}

    /** Call only after successful full proof; an existing outer transaction retains ownership.
     * @param array{id:string,user_id:int,hash:string}|null $replaced
     */
    public function issue(AuthenticatedUser $user, ?string $userAgent = null, ?array $replaced = null): IssuedLogin
    {
        $own = !$this->pdo->inTransaction();
        if ($own) $this->pdo->beginTransaction();
        try {
            $old = $replaced ?? SessionManager::replacedLoginBinding();
            // Native callers prelock these accounts via lockAccountPolicy before
            // touching native/factor rows. A newly inserted sign-up account is private
            // to its creating transaction, so no other issuer can hold that row yet.
            $accounts = array_unique([$user->id, ...($old === null ? [] : [$old['user_id']])]);
            sort($accounts, SORT_NUMERIC);
            foreach ($accounts as $id) $this->query('SELECT id FROM users WHERE id = :id FOR NO KEY UPDATE', ['id' => $id]);
            $this->assertAccount($user);
            $this->assertPendingNotRevoked($user);
            $this->query('SELECT id FROM login_sessions WHERE user_id = :user ORDER BY id FOR UPDATE', ['user' => $user->id])->fetchAll();
            if ($old !== null) {
                $this->retireBinding($old['user_id'], $old['id'], $old['hash'], 'replaced');
            }
            // Every unrevoked login counts, idle-expired ones too, and the least recently used go first,
            // as before #489. That keeps the registry bounded on an installation whose idle sweep
            // was never confirmed: expired logins are inert, and the cap still evicts them. An evicted
            // login that had already expired is recorded as idle, so its holder is told to sign in.
            $rows = $this->query(<<<'SQL'
SELECT id, idle_expires_at <= clock_timestamp() AS idle FROM login_sessions
WHERE user_id = :user AND session_version = :version AND revoked_at IS NULL
ORDER BY last_seen_at DESC, id DESC OFFSET :keep
SQL, ['user' => $user->id, 'version' => $user->sessionVersion, 'keep' => self::MAXIMUM_SESSIONS - 1])->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) $this->retire($user->id, (string) $row['id'], self::truthy($row['idle']) ? 'idle' : 'evicted');
            $issued = new IssuedLogin(Base64Url::encode(random_bytes(32)), $user->id, $user->sessionVersion, bin2hex(random_bytes(32)));
            $this->query(<<<'SQL'
INSERT INTO login_sessions (id, user_id, session_version, binding_hash, client_hint, idle_expires_at)
VALUES (:id, :user, :version, :hash, :hint, clock_timestamp() + :window * interval '1 second')
SQL, ['id' => $issued->id, 'user' => $user->id, 'version' => $user->sessionVersion,
                'hash' => hash('sha256', $issued->token), 'hint' => self::clientHint($userAgent),
                'window' => self::idleWindowSeconds()]);
            if ($own) $this->pdo->commit();
            return $issued;
        } catch (Throwable $exception) {
            if ($own && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public static function clientHint(?string $userAgent): string
    {
        $ua = substr($userAgent ?? '', 0, 512);
        $client = match (true) {
            str_contains($ua, 'ChitChat-Mobile') => 'ChitChat app',
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'Firefox/'), str_contains($ua, 'FxiOS/') => 'Firefox',
            str_contains($ua, 'Chrome/'), str_contains($ua, 'CriOS/') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            default => 'Unknown client',
        };
        $platform = match (true) {
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone'), str_contains($ua, 'iPad') => 'iOS',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Macintosh'), str_contains($ua, 'Mac OS') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => null,
        };
        return $client . ($platform === null ? '' : ' on ' . $platform);
    }

    /**
     * Endings that nobody did from another device: an idle login (#489), and one ended by the
     * sign-in provider's account system (bin/chitchat-revoke, #496). Holders get
     * authentication_required, never session_revoked's "signed out from another device".
     */
    private const NEUTRAL_REASONS = ['idle', 'provider_revoked'];

    /**
     * Null means active; a revoked reason is disclosed only with both holder proofs.
     * A login that went unused past its idle expiry (#489) gets authentication_required, never
     * session_revoked: nobody signed it out from another device.
     */
    public function invalidReason(int $userId, int $version, string $id, string $hash, bool $touch = false): ?string
    {
        $row = $this->query(<<<'SQL'
SELECT revoked_at, revoked_reason, idle_expires_at <= clock_timestamp() AS idle FROM login_sessions
WHERE id = :id AND user_id = :user AND session_version = :version AND binding_hash = :hash
SQL, ['id' => $id, 'user' => $userId, 'version' => $version, 'hash' => $hash])->fetch();
        if (!is_array($row)) return 'authentication_required';
        if ($row['revoked_at'] !== null) return in_array($row['revoked_reason'], self::NEUTRAL_REASONS, true) ? 'authentication_required' : 'session_revoked';
        // Checked before the touch, so a late request never revives an expired login.
        if (self::truthy($row['idle'])) return 'authentication_required';
        // Optional-auth checks can run after native/factor row locks. Never turn
        // a read into a login-row lock ahead of the account lock in an outer transaction.
        if ($touch && !$this->pdo->inTransaction()) {
            $this->query(<<<'SQL'
UPDATE login_sessions
SET last_seen_at = clock_timestamp(), idle_expires_at = clock_timestamp() + :window * interval '1 second'
WHERE id = :id AND revoked_at IS NULL AND idle_expires_at > clock_timestamp()
  AND last_seen_at < clock_timestamp() - interval '5 minutes'
SQL, ['id' => $id, 'window' => self::idleWindowSeconds()]);
        }
        return null;
    }

    public function requireBound(AuthenticatedUser $user, string $hash): void
    {
        $row = $this->query(<<<'SQL'
SELECT revoked_at, revoked_reason, idle_expires_at <= clock_timestamp() AS idle FROM login_sessions
WHERE user_id = :user AND session_version = :version AND binding_hash = :hash
SQL, ['user' => $user->id, 'version' => $user->sessionVersion, 'hash' => $hash])->fetch();
        if (is_array($row) && (in_array($row['revoked_reason'], self::NEUTRAL_REASONS, true) || ($row['revoked_at'] === null && self::truthy($row['idle'])))) {
            throw new ApiException(401, 'authentication_required', 'Authentication is required.');
        }
        if (!is_array($row) || $row['revoked_at'] !== null) {
            throw new ApiException(401, 'session_revoked', 'This sign-in is no longer active. Sign in again.');
        }
    }

    /** @return list<array{id:string,current:bool,created_at:string,last_active_at:string,client_hint:string,device_label:?string}> */
    public function list(AuthenticatedUser $actor, string $currentId): array
    {
        $rows = $this->query(<<<'SQL'
SELECT l.id, date_trunc('minute', l.created_at) AS created_at,
       date_trunc('minute', l.last_seen_at) AS last_active_at, l.client_hint,
       (SELECT s.device_label FROM push_subscriptions s
        WHERE s.user_id = l.user_id AND s.session_version = l.session_version AND s.session_binding_hash = l.binding_hash
          AND s.device_label IS NOT NULL
        ORDER BY s.last_used_at DESC NULLS LAST, s.id DESC LIMIT 1) AS device_label
FROM login_sessions l
WHERE l.user_id = :user AND l.session_version = :version AND l.revoked_at IS NULL
  AND l.idle_expires_at > clock_timestamp()
ORDER BY (l.id = :current) DESC, l.last_seen_at DESC, l.id DESC
SQL, ['user' => $actor->id, 'version' => $actor->sessionVersion, 'current' => $currentId])->fetchAll();
        return array_values(array_map(static fn (array $row): array => [
            'id' => (string) $row['id'], 'current' => $row['id'] === $currentId,
            'created_at' => (new \DateTimeImmutable((string) $row['created_at']))->format(DATE_ATOM),
            'last_active_at' => (new \DateTimeImmutable((string) $row['last_active_at']))->format(DATE_ATOM),
            'client_hint' => (string) $row['client_hint'],
            'device_label' => $row['device_label'] === null ? null : (string) $row['device_label'],
        ], $rows));
    }

    /** Null target revokes all others; the current login's ID and token remain unchanged. */
    public function revoke(AuthenticatedUser $actor, string $currentId, string $hash, ?string $target, string $ip): int
    {
        if ($target !== null && preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $target) !== 1) {
            throw new ApiException(400, 'validation_error', 'Provide a valid session id.');
        }
        $this->pdo->beginTransaction();
        try {
            $this->query('SELECT id FROM users WHERE id = :id FOR NO KEY UPDATE', ['id' => $actor->id]);
            $this->assertAccount($actor);
            $this->query('SELECT id FROM login_sessions WHERE user_id = :user ORDER BY id FOR UPDATE', ['user' => $actor->id])->fetchAll();
            $reason = $this->invalidReason($actor->id, $actor->sessionVersion, $currentId, $hash);
            if ($reason !== null) throw new ApiException(401, $reason, 'Sign in again before managing sessions.');
            if ($target === $currentId) throw new ApiException(409, 'current_session', 'Use Sign out to end this sign-in.');
            $rows = $this->query('SELECT id, revoked_at FROM login_sessions WHERE user_id = :user ORDER BY id',
                ['user' => $actor->id])->fetchAll();
            $found = $target === null;
            $count = 0;
            foreach ($rows as $row) {
                if ($row['id'] === $currentId || ($target !== null && $row['id'] !== $target)) continue;
                $found = true;
                if ($row['revoked_at'] !== null) continue;
                $this->retire($actor->id, (string) $row['id'], 'revoked');
                $count++;
            }
            if (!$found) throw new ApiException(404, 'session_not_found', 'This session was not found.');
            (new AuditLogger($this->pdo))->log($actor->id, 'auth.sessions_revoked', 'user', (string) $actor->id,
                ['count' => $count, 'session_id' => $target], $ip);
            $this->pdo->commit();
            return $count;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /**
     * Ends every current sign-in of an account, with its push subscriptions, for a sign-in
     * provider that withdrew access (bin/chitchat-revoke, #496). Retiring is all it does: no
     * flag and no session-version bump, so the next sign-in works as usual once the provider
     * allows it again. The logins end as provider_revoked, so their holders aren't told about
     * another device. Runs in the caller's transaction.
     *
     * @return array{logins:int, push_subscriptions:int}
     */
    public function revokeAllInTransaction(int $userId): array
    {
        if (!$this->pdo->inTransaction()) throw new \RuntimeException('Revoking every sign-in requires a transaction.');
        $this->query('SELECT id FROM users WHERE id = :id FOR NO KEY UPDATE', ['id' => $userId]);
        $rows = $this->query('SELECT id FROM login_sessions WHERE user_id = :user AND revoked_at IS NULL ORDER BY id FOR UPDATE',
            ['user' => $userId])->fetchAll();
        $logins = 0;
        $subscriptions = 0;
        foreach ($rows as $row) {
            $subscriptions += $this->retire($userId, (string) $row['id'], 'provider_revoked');
            $logins++;
        }

        return ['logins' => $logins, 'push_subscriptions' => $subscriptions];
    }

    /** Explicit logout: keep a tombstone, remove its subscriptions atomically. */
    public function logout(int $userId, string $id, string $hash): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->query('SELECT id FROM users WHERE id = :id FOR NO KEY UPDATE', ['id' => $userId]);
            $this->retireBinding($userId, $id, $hash, 'signed_out');
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function prune(): int
    {
        return $this->query("DELETE FROM login_sessions WHERE revoked_at < clock_timestamp() - interval '7 days'")->rowCount();
    }

    /**
     * A second factor that began before the sign-in provider withdrew access can't finish (#496).
     * Checked again here, under the account lock bin/chitchat-revoke takes first, so a revoke
     * either is seen or waits and then ends this new login too.
     */
    private function assertPendingNotRevoked(AuthenticatedUser $user): void
    {
        $pending = $_SESSION['pending_mfa'] ?? null;
        if (!is_array($pending) || ($pending['user_id'] ?? null) !== $user->id || !array_key_exists('sign_ins_revoked_at', $pending)) {
            return;
        }
        $current = $this->query('SELECT sign_ins_revoked_at FROM users WHERE id = :id', ['id' => $user->id])->fetchColumn();
        if (($current === null || $current === false ? null : (string) $current) !== $pending['sign_ins_revoked_at']) {
            // Let it go, so the next sign-in starts afresh.
            unset($_SESSION['pending_mfa'], $_SESSION['webauthn_ceremony']);
            throw new ApiException(401, 'authentication_required', 'Authentication is required.');
        }
    }

    private function assertAccount(AuthenticatedUser $user): void
    {
        $row = $this->query('SELECT session_version, account_state FROM users WHERE id = :id', ['id' => $user->id])->fetch();
        if (!is_array($row) || $row['account_state'] !== 'active' || (int) $row['session_version'] !== $user->sessionVersion
            || (new UserRepository($this->pdo))->activeBan($user->id) !== null) {
            throw new ApiException(401, 'authentication_required', 'Authentication is required.');
        }
    }

    /** @param 'replaced'|'signed_out' $reason */
    private function retireBinding(int $userId, string $id, string $hash, string $reason): void
    {
        $row = $this->query('SELECT id FROM login_sessions WHERE id = :id AND user_id = :user AND binding_hash = :hash FOR UPDATE',
            ['id' => $id, 'user' => $userId, 'hash' => $hash])->fetchColumn();
        if ($row !== false) $this->retire($userId, $id, $reason);
    }

    /**
     * Retires a login and deletes its push subscriptions in the caller's transaction. A login
     * keeps the first reason it was retired for.
     *
     * @param 'revoked'|'signed_out'|'replaced'|'evicted'|'idle'|'provider_revoked' $reason
     * @return int push subscriptions deleted
     */
    private function retire(int $userId, string $id, string $reason): int
    {
        $row = $this->query(<<<'SQL'
UPDATE login_sessions
SET revoked_reason = CASE WHEN revoked_at IS NULL THEN :reason ELSE revoked_reason END,
    revoked_at = COALESCE(revoked_at, clock_timestamp())
WHERE id = :id AND user_id = :user RETURNING binding_hash
SQL, ['id' => $id, 'user' => $userId, 'reason' => $reason])->fetchColumn();
        if (!is_string($row)) return 0;
        return $this->query('DELETE FROM push_subscriptions WHERE user_id = :user AND session_binding_hash = :hash',
            ['user' => $userId, 'hash' => $row])->rowCount();
    }

    /**
     * Idle logins and the push subscriptions their retirement would delete, exactly as the sweep
     * would decide: already expired (final), or expired once re-stamped with the current setting.
     *
     * @return array{idle_login_sessions:int,idle_login_push_subscriptions:int}
     */
    public function idleCounts(int $idleSeconds): array
    {
        $window = $idleSeconds + self::IDLE_GRACE_SECONDS;
        $sessions = $this->query(<<<'SQL'
SELECT COUNT(*) FROM login_sessions
WHERE revoked_at IS NULL
  AND (idle_expires_at <= clock_timestamp() OR last_seen_at + :window * interval '1 second' <= clock_timestamp())
SQL, ['window' => $window])->fetchColumn();
        $subscriptions = $this->query(<<<'SQL'
SELECT COUNT(DISTINCT s.id) FROM push_subscriptions s
JOIN login_sessions l ON l.user_id = s.user_id AND l.binding_hash = s.session_binding_hash
WHERE l.revoked_at IS NULL
  AND (l.idle_expires_at <= clock_timestamp() OR l.last_seen_at + :window * interval '1 second' <= clock_timestamp())
SQL, ['window' => $window])->fetchColumn();
        return ['idle_login_sessions' => (int) $sessions, 'idle_login_push_subscriptions' => (int) $subscriptions];
    }

    /**
     * The maintenance sweep (#489): re-stamps the expiry of every login that hasn't expired yet with
     * the current setting, then retires those past it with their push subscriptions. Expiry is final:
     * a raised setting never revives a login that requests already refused. One transaction per
     * account, locking the account before its logins, the order every other registry writer uses, so
     * it never holds many account locks against bulk writers (lockdown sign-out, guest ending).
     * Runs only once an operator has confirmed it (see MaintenanceCoordinator). It manages its own
     * transactions: beginTransaction() refuses an outer one.
     *
     * @return array{idle_login_sessions:int,idle_login_push_subscriptions:int}
     */
    public function sweepIdle(int $idleSeconds): array
    {
        $window = $idleSeconds + self::IDLE_GRACE_SECONDS;
        $retired = 0;
        $subscriptions = 0;
        $after = 0;
        while (true) {
            $accounts = array_map('intval', $this->query(<<<'SQL'
SELECT DISTINCT user_id FROM login_sessions WHERE revoked_at IS NULL AND user_id > :after ORDER BY user_id LIMIT :limit
SQL, ['after' => $after, 'limit' => self::SWEEP_BATCH])->fetchAll(PDO::FETCH_COLUMN));
            if ($accounts === []) break;
            foreach ($accounts as $account) {
                $this->pdo->beginTransaction();
                try {
                    $this->query('SELECT id FROM users WHERE id = :id FOR NO KEY UPDATE', ['id' => $account]);
                    $this->query('SELECT id FROM login_sessions WHERE user_id = :user ORDER BY id FOR UPDATE', ['user' => $account])->fetchAll();
                    $this->query(<<<'SQL'
UPDATE login_sessions SET idle_expires_at = last_seen_at + :window * interval '1 second'
WHERE user_id = :user AND revoked_at IS NULL AND idle_expires_at > clock_timestamp()
  AND idle_expires_at IS DISTINCT FROM last_seen_at + :same_window * interval '1 second'
SQL, ['user' => $account, 'window' => $window, 'same_window' => $window]);
                    $idle = $this->query(<<<'SQL'
SELECT id FROM login_sessions WHERE user_id = :user AND revoked_at IS NULL AND idle_expires_at <= clock_timestamp() ORDER BY id
SQL, ['user' => $account])->fetchAll(PDO::FETCH_COLUMN);
                    foreach ($idle as $id) {
                        $subscriptions += $this->retire($account, (string) $id, 'idle');
                        $retired++;
                    }
                    $this->pdo->commit();
                } catch (Throwable $exception) {
                    if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                    throw $exception;
                }
            }
            $after = $accounts[array_key_last($accounts)];
        }
        return ['idle_login_sessions' => $retired, 'idle_login_push_subscriptions' => $subscriptions];
    }

    /** The stamp for a login used now: SESSION_IDLE_DAYS plus the touch interval's grace. */
    private static function idleWindowSeconds(): int
    {
        return SessionManager::idleSeconds() + self::IDLE_GRACE_SECONDS;
    }

    private static function truthy(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === 1 || $value === '1';
    }

    /** @param array<string,mixed> $parameters */
    private function query(string $sql, array $parameters = []): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        if ($statement === false) throw new RuntimeException('Unable to prepare login-session operation.');
        foreach ($parameters as $name => $value) $statement->bindValue(':' . $name, $value, is_int($value) ? PDO::PARAM_INT : ($value === null ? PDO::PARAM_NULL : PDO::PARAM_STR));
        $statement->execute();
        return $statement;
    }
}
