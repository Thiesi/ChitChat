<?php

declare(strict_types=1);

namespace ChitChat\Upload;

use ChitChat\Audit\AuditLogger;
use ChitChat\Auth\AuthenticatedUser;
use ChitChat\Auth\Oidc\OidcProvider;
use ChitChat\Http\ApiException;
use ChitChat\Realtime\EventRepository;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

/**
 * Uploads can require a trusted account (#496).
 *
 * While system_settings.uploads_need_trust is on, a member may upload attachments or a profile
 * picture only if trusted: by a steward (users.upload_trust_steward TRUE), or by a sign-in
 * provider's upload grant (users.upload_trust_provider_at set). Guests never upload. While the
 * setting is off, every member may upload, as before.
 *
 * Steward trust has three states. NULL is undecided: the account was created while uploads
 * needed no trust. Switching the setting on decides every undecided member: provider-linked
 * accounts get provider trust (so losing the provider's grant later takes effect) and steward
 * FALSE; every other account gets steward TRUE. An account created while the setting is on
 * starts at FALSE. Switching off changes no trust. So switching on again decides only the
 * accounts created while it was off, and a steward's "not trusted" is never undone by a switch.
 *
 * Whenever an account's effective permission changes, it gets an uploads_allowed_changed event;
 * switching the setting sends one to every connection, without a value.
 */
final class UploadTrustService
{
    private readonly AuditLogger $audit;
    private readonly EventRepository $events;

    /** Roles that may grant or remove steward trust: those that may remove a profile picture. */
    public const STEWARD_ROLES = ['super_admin', 'admin', 'chat_admin', 'global_moderator'];

    public function __construct(private readonly PDO $pdo)
    {
        $this->audit = new AuditLogger($pdo);
        $this->events = new EventRepository($pdo);
    }

    /** session.php's uploads_allowed: null signed out, false for guests, true while the setting is off. */
    public function allowedFor(?AuthenticatedUser $user): ?bool
    {
        if ($user === null) {
            return null;
        }
        if ($user->guest) {
            return false;
        }

        return $this->effective($user->id);
    }

    /** Refuses an upload by an untrusted account while uploads need trust. */
    public function assertMayUpload(AuthenticatedUser $actor): void
    {
        if (!$actor->guest && !$this->effective($actor->id)) {
            throw new ApiException(403, 'upload_trust_required', 'Uploading files needs a trusted account on this server.');
        }
    }

    public function isStewardRole(AuthenticatedUser $actor): bool
    {
        foreach (self::STEWARD_ROLES as $role) {
            if ($actor->hasRole($role)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{steward:?bool, provider:bool} */
    public function state(int $userId): array
    {
        $row = $this->run('SELECT upload_trust_steward::int AS steward, (upload_trust_provider_at IS NOT NULL)::int AS provider_set FROM users WHERE id = :id', ['id' => $userId])->fetch();
        if (!is_array($row)) {
            throw new ApiException(404, 'user_not_found', 'User not found.');
        }

        return [
            'steward' => $row['steward'] === null ? null : (int) $row['steward'] === 1,
            'provider' => (int) $row['provider_set'] === 1,
        ];
    }

    /**
     * A steward grants or removes trust for a member account. Allowed whether or not the setting
     * is on, so stewards can prepare before switching it on.
     *
     * @return array{steward:?bool, provider:bool, uploads_allowed:bool}
     */
    public function setSteward(AuthenticatedUser $actor, int $userId, bool $trusted, string $ipAddress): array
    {
        if (!$this->isStewardRole($actor)) {
            throw new ApiException(403, 'forbidden', 'Only stewards may change upload trust.');
        }
        if ($userId === $actor->id) {
            throw new ApiException(409, 'own_upload_trust', 'Ask another steward to change your own upload trust.');
        }

        return $this->transaction(function () use ($actor, $userId, $trusted, $ipAddress): array {
            $this->lockSettings();
            $target = $this->run("SELECT account_kind FROM users WHERE id = :id FOR NO KEY UPDATE", ['id' => $userId])->fetchColumn();
            if ($target === false) {
                throw new ApiException(404, 'user_not_found', 'User not found.');
            }
            if ($target !== 'member') {
                throw new ApiException(409, 'guest_upload_trust', 'Guests never upload.');
            }
            $before = $this->effective($userId);
            $old = $this->state($userId)['steward'];
            $this->run(<<<'SQL'
UPDATE users
SET upload_trust_steward = :trusted, upload_trust_steward_at = NOW(), upload_trust_steward_by = :actor
WHERE id = :id
SQL, ['trusted' => $trusted ? 'true' : 'false', 'actor' => $actor->id, 'id' => $userId]);
            if ($old !== $trusted) {
                $this->audit->log($actor->id, 'moderation.upload_trust_changed', 'user', (string) $userId,
                    ['trusted' => $trusted], $ipAddress);
            }
            $this->announceIfChanged($userId, $before, $actor->id);

            return $this->state($userId) + ['uploads_allowed' => $this->effective($userId)];
        });
    }

    /**
     * Syncs provider trust from fresh, verified claims of the account connected to that provider
     * subject, at every sign-in or step-up with it (#496). No account, or a provider that passes
     * no grants: nothing happens. Audited and announced only when something changes.
     */
    public function syncProvider(string $provider, string $subject, bool $held, string $ipAddress): void
    {
        if (!OidcProvider::passesGrants($provider)) {
            return;
        }
        $userId = $this->run('SELECT user_id FROM user_identities WHERE provider = :provider AND subject = :subject',
            ['provider' => $provider, 'subject' => $subject])->fetchColumn();
        if ($userId === false) {
            return;
        }
        $this->setProvider((int) $userId, $held, 'auth.provider_upload_grant_synced', ['provider' => $provider, 'held' => $held], $ipAddress);
    }

    /**
     * A provider account was disconnected (unlinked, or forgotten by the provider's hook): trust
     * that came from it goes too, since nothing could revoke it any more. Steward trust stays.
     */
    public function providerDisconnected(int $userId, string $provider, string $source, string $ipAddress): bool
    {
        if (!OidcProvider::passesGrants($provider)) {
            return false;
        }

        return $this->setProvider($userId, false, 'auth.provider_upload_grant_synced',
            ['provider' => $provider, 'held' => false, 'source' => $source], $ipAddress);
    }

    /** bin/chitchat-revoke … chitchat-uploads: removes provider trust; steward trust stays. */
    public function revokeProvider(int $userId, string $provider): bool
    {
        return $this->setProvider($userId, false, 'auth.provider_upload_grant_revoked', ['provider' => $provider, 'source' => 'cli'], '127.0.0.1');
    }

    /**
     * Called inside the transaction that creates a member account, after its row exists: while
     * uploads need trust, a new account starts not trusted (steward FALSE), so a later switch
     * off and on again doesn't trust it.
     */
    public function decideNewMember(int $userId): void
    {
        $this->run(<<<'SQL'
UPDATE users
SET upload_trust_steward = FALSE, upload_trust_steward_at = NOW()
WHERE id = :id AND (SELECT uploads_need_trust FROM system_settings WHERE id = 1)
SQL, ['id' => $userId]);
    }

    /**
     * Called inside the transaction that creates an account through a provider sign-up, after
     * its identity row: the sign-up token's upload grant gives provider trust at once (#496).
     * Only providers that pass grants count. No event: the account has no session yet.
     */
    public function grantProviderAtSignUp(int $userId, string $provider): void
    {
        if (!$this->pdo->inTransaction()) {
            throw new RuntimeException('A sign-up grant needs the account-creation transaction.');
        }
        if (!OidcProvider::passesGrants($provider)) {
            return;
        }
        $this->run("UPDATE users SET upload_trust_provider_at = NOW() WHERE id = :id AND account_kind = 'member'", ['id' => $userId]);
        $this->audit->log(null, 'auth.provider_upload_grant_synced', 'user', (string) $userId,
            ['provider' => $provider, 'held' => true, 'source' => 'sign_up'], '127.0.0.1');
    }

    /**
     * Called by the system-settings update, inside its transaction with system_settings locked,
     * when uploads_need_trust changes. Switching on decides every undecided member account.
     * Either way every connection is told to re-read session.php.
     *
     * @return array{provider_trusted:int, steward_trusted:int}
     */
    public function settingSwitched(bool $on, AuthenticatedUser $actor, string $ipAddress): array
    {
        if (!$this->pdo->inTransaction()) {
            throw new RuntimeException('Switching upload trust requires the settings transaction.');
        }
        $decided = ['provider_trusted' => 0, 'steward_trusted' => 0];
        if ($on) {
            $providers = '{' . implode(',', OidcProvider::grantingProviders()) . '}';
            $decided['provider_trusted'] = $this->run(<<<'SQL'
UPDATE users u
SET upload_trust_steward = FALSE, upload_trust_steward_at = NOW(), upload_trust_steward_by = :actor,
    upload_trust_provider_at = COALESCE(u.upload_trust_provider_at, NOW())
WHERE u.account_kind = 'member' AND u.upload_trust_steward IS NULL
  AND EXISTS (SELECT 1 FROM user_identities i WHERE i.user_id = u.id AND i.provider = ANY (CAST(:providers AS text[])))
SQL, ['actor' => $actor->id, 'providers' => $providers])->rowCount();
            $decided['steward_trusted'] = $this->run(<<<'SQL'
UPDATE users
SET upload_trust_steward = TRUE, upload_trust_steward_at = NOW(), upload_trust_steward_by = :actor
WHERE account_kind = 'member' AND upload_trust_steward IS NULL
SQL, ['actor' => $actor->id])->rowCount();
            $this->audit->log($actor->id, 'system.upload_trust_decided', 'system_settings', '1', $decided, $ipAddress);
        }
        // To everyone, without a value (null: re-read session.php). An empty payload would encode as [].
        $this->events->publish('uploads_allowed_changed', ['uploads_allowed' => null], actorUserId: $actor->id);

        return $decided;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function setProvider(int $userId, bool $held, string $action, array $metadata, string $ipAddress): bool
    {
        // Joining a caller's transaction (the app's link, the forget hook), the caller may already
        // hold the account's row lock; a settings lock after it would invert the settings switch's
        // order (settings, then users). The settings lock only sharpens the announcement, and a
        // switch tells every connection anyway, so it is taken only in our own transaction.
        $joined = $this->pdo->inTransaction();
        return $this->transaction(function () use ($userId, $held, $action, $metadata, $ipAddress, $joined): bool {
            if (!$joined) {
                $this->lockSettings();
            }
            $row = $this->run("SELECT account_kind, (upload_trust_provider_at IS NOT NULL)::int AS had FROM users WHERE id = :id FOR NO KEY UPDATE",
                ['id' => $userId])->fetch();
            if (!is_array($row) || $row['account_kind'] !== 'member' || ((int) $row['had'] === 1) === $held) {
                return false;
            }
            $before = $this->effective($userId);
            $this->run(<<<'SQL'
UPDATE users SET upload_trust_provider_at = CASE WHEN CAST(:held AS boolean) THEN NOW() END WHERE id = :id
SQL, ['held' => $held ? 'true' : 'false', 'id' => $userId]);
            $this->audit->log(null, $action, 'user', (string) $userId, $metadata, $ipAddress);
            $this->announceIfChanged($userId, $before, null);

            return true;
        });
    }

    /** Whether a member may upload right now. */
    private function effective(int $userId): bool
    {
        $allowed = $this->run(<<<'SQL'
SELECT (NOT s.uploads_need_trust
        OR (u.account_kind = 'member' AND (u.upload_trust_steward IS TRUE OR u.upload_trust_provider_at IS NOT NULL)))::int
FROM system_settings s, users u
WHERE s.id = 1 AND u.id = :id
SQL, ['id' => $userId])->fetchColumn();

        return $allowed !== false && (int) $allowed === 1;
    }

    private function announceIfChanged(int $userId, bool $before, ?int $actorUserId): void
    {
        $after = $this->effective($userId);
        if ($after !== $before) {
            $this->events->publish('uploads_allowed_changed', ['uploads_allowed' => $after],
                targetUserId: $userId, actorUserId: $actorUserId);
        }
    }

    /** Serializes with a switch of the setting, which holds this row FOR UPDATE. */
    private function lockSettings(): void
    {
        $this->run('SELECT id FROM system_settings WHERE id = 1 FOR SHARE');
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function transaction(callable $work): mixed
    {
        // Inside a caller's transaction (the native sign-in flow, say) the work joins it.
        $own = !$this->pdo->inTransaction();
        if ($own) {
            $this->pdo->beginTransaction();
        }
        try {
            $result = $work();
            if ($own) {
                $this->pdo->commit();
            }

            return $result;
        } catch (Throwable $exception) {
            if ($own) {
                $this->rollBackIfOpen();
            }
            throw $exception;
        }
    }

    private function rollBackIfOpen(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    /** @param array<string, mixed> $parameters */
    private function run(string $sql, array $parameters = []): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        if ($statement === false) {
            throw new RuntimeException('Unable to prepare an upload-trust query.');
        }
        $statement->execute($parameters);

        return $statement;
    }
}
