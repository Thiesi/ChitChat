<?php

declare(strict_types=1);

namespace ChitChat\Auth\Oidc;

use ChitChat\Audit\AuditLogger;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Forgets a provider account that no longer exists there (#441): the central
 * login's account tool calls bin/chitchat-oidc-forget when an account is deleted.
 *
 * It removes the connection and ends every ChitChat sign-in of that account,
 * because sessions don't record how they were signed in. The ChitChat account
 * itself stays: it may have a password or another provider, and deleting it is
 * not the hook's call. Forgetting an unknown subject changes nothing.
 */
final class IdentityForgetter
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Checks the arguments without touching the configuration or the database. */
    public static function validate(string $provider, string $subject): void
    {
        if (!OidcProvider::isKnown($provider)) {
            throw new ForgetArgumentException('Unknown sign-in provider.');
        }
        if ($subject === '' || strlen($subject) > 255) {
            throw new ForgetArgumentException('The subject must be 1-255 bytes.');
        }
    }

    /**
     * @return array{forgotten:bool, user_id:?int, last_sign_in_method:bool}
     *         last_sign_in_method: the account now has no password and no other provider
     */
    public function forget(string $provider, string $subject): array
    {
        self::validate($provider, $subject);

        $this->pdo->beginTransaction();
        try {
            // The account first, then its identity: the order sign-in, the native
            // flow and account closure lock in, so none of them can deadlock with it.
            $userId = null;
            $gone = false;
            for ($attempt = 0; $attempt < 3 && $userId === null && !$gone; $attempt++) {
                $candidate = $this->scalar('SELECT user_id FROM user_identities WHERE provider = :provider AND subject = :subject',
                    ['provider' => $provider, 'subject' => $subject]);
                if ($candidate === false) {
                    $gone = true;
                    break;
                }
                // NO KEY UPDATE: no key changes here, so audit and event rows' FK KEY SHARE
                // locks on the account stay unblocked (AccountLocks, #248).
                $this->scalar('SELECT id FROM users WHERE id = :id FOR NO KEY UPDATE', ['id' => (int) $candidate]);
                // Still connected to that account? (It may have moved meanwhile; then look again.)
                $locked = $this->scalar('SELECT user_id FROM user_identities WHERE provider = :provider AND subject = :subject FOR UPDATE',
                    ['provider' => $provider, 'subject' => $subject]);
                if ($locked === false) {
                    $gone = true;
                } elseif ((int) $locked === (int) $candidate) {
                    $userId = (int) $locked;
                }
            }
            if ($userId === null && !$gone) {
                // Moving between accounts under our feet: fail (exit 1), so the caller retries.
                throw new RuntimeException('The sign-in kept changing accounts; try again.');
            }
            if ($userId === null) {
                $this->pdo->commit();

                return ['forgotten' => false, 'user_id' => null, 'last_sign_in_method' => false];
            }
            $this->execute('DELETE FROM user_identities WHERE provider = :provider AND subject = :subject',
                ['provider' => $provider, 'subject' => $subject]);
            // 0051's trigger revokes every registered login and the push subscriptions.
            $this->execute('UPDATE users SET session_version = session_version + 1 WHERE id = :id', ['id' => $userId]);
            $remaining = (int) $this->scalar('SELECT COUNT(*) FROM user_identities WHERE user_id = :id', ['id' => $userId]);
            $hasPassword = (int) $this->scalar('SELECT has_password::int FROM users WHERE id = :id', ['id' => $userId]) === 1;
            $lastMethod = !$hasPassword && $remaining === 0;
            (new AuditLogger($this->pdo))->log(null, 'account.identity_forgotten', 'user', (string) $userId,
                ['provider' => $provider, 'source' => 'cli', 'last_sign_in_method' => $lastMethod], '127.0.0.1');
            // Trust that came from this provider goes with it (#496).
            (new \ChitChat\Upload\UploadTrustService($this->pdo))->providerDisconnected($userId, $provider, 'forget', '127.0.0.1');
            $this->pdo->commit();

            return ['forgotten' => true, 'user_id' => $userId, 'last_sign_in_method' => $lastMethod];
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @param array<string, int|string> $parameters */
    private function scalar(string $sql, array $parameters): mixed
    {
        $statement = $this->pdo->prepare($sql);
        if ($statement === false) {
            throw new RuntimeException('Unable to prepare identity lookup.');
        }
        $statement->execute($parameters);

        return $statement->fetchColumn();
    }

    /** @param array<string, int|string> $parameters */
    private function execute(string $sql, array $parameters): void
    {
        $statement = $this->pdo->prepare($sql);
        if ($statement === false) {
            throw new RuntimeException('Unable to prepare identity change.');
        }
        $statement->execute($parameters);
    }
}
