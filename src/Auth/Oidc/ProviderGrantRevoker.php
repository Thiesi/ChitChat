<?php

declare(strict_types=1);

namespace ChitChat\Auth\Oidc;

use ChitChat\Audit\AuditLogger;
use ChitChat\Auth\LoginSessionRepository;
use ChitChat\Upload\UploadTrustService;
use PDO;
use RuntimeException;
use Throwable;

/**
 * A sign-in provider's account system withdrew a grant (#496): bin/chitchat-revoke.
 *
 * - Access (`chitchat`): every current sign-in of the connected account ends, with its push
 *   subscriptions. Nothing else is stored, no flag and no session-version bump, because the
 *   account system also calls this to disable an account without removing the grant and
 *   calls nothing to enable it again. The next sign-in then works as usual, once the provider
 *   lets it through.
 * - Uploads (`chitchat-uploads`): the provider's upload trust goes; a steward's stays.
 *
 * An unknown subject changes nothing.
 */
final class ProviderGrantRevoker
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Checks the arguments without touching the configuration or the database. */
    public static function validate(string $subject, string $grant): void
    {
        if ($subject === '' || strlen($subject) > 255 || preg_match('/[\x00-\x1F\x7F]/', $subject) === 1) {
            throw new RevokeArgumentException('The subject must be 1-255 bytes without control characters.');
        }
        if (!in_array($grant, OidcProvider::grantNames(), true)) {
            throw new RevokeArgumentException(sprintf('Unknown grant; use %s.', implode(' or ', OidcProvider::grantNames())));
        }
    }

    /**
     * @return array{user_id:?int, provider:?string, logins:int, push_subscriptions:int, upload_trust_removed:bool}
     */
    public function revoke(string $subject, string $grant): array
    {
        self::validate($subject, $grant);
        $result = ['user_id' => null, 'provider' => null, 'logins' => 0, 'push_subscriptions' => 0, 'upload_trust_removed' => false];
        [$provider, $userId] = $this->connectedAccount($subject);
        if ($userId === null) {
            return $result;
        }
        $result['user_id'] = $userId;
        $result['provider'] = $provider;

        if ($grant === OidcProvider::grantNames()['uploads']) {
            $result['upload_trust_removed'] = (new UploadTrustService($this->pdo))->revokeProvider($userId, (string) $provider);

            return $result;
        }

        $this->pdo->beginTransaction();
        try {
            $ended = (new LoginSessionRepository($this->pdo))->revokeAllInTransaction($userId);
            (new AuditLogger($this->pdo))->log(null, 'auth.provider_access_revoked', 'user', (string) $userId,
                ['provider' => $provider, 'source' => 'cli'] + $ended, '127.0.0.1');
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        $result['logins'] = $ended['logins'];
        $result['push_subscriptions'] = $ended['push_subscriptions'];

        return $result;
    }

    /** @return array{0:?string, 1:?int} the granting provider and account connected to that subject */
    private function connectedAccount(string $subject): array
    {
        foreach (OidcProvider::grantingProviders() as $provider) {
            $statement = $this->pdo->prepare('SELECT user_id FROM user_identities WHERE provider = :provider AND subject = :subject');
            if ($statement === false) {
                throw new RuntimeException('Unable to prepare identity lookup.');
            }
            $statement->execute(['provider' => $provider, 'subject' => $subject]);
            $userId = $statement->fetchColumn();
            if ($userId !== false) {
                return [$provider, (int) $userId];
            }
        }

        return [null, null];
    }
}
