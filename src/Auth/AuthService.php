<?php

declare(strict_types=1);
namespace ChitChat\Auth;

use ChitChat\Admin\LockdownService;
use ChitChat\Audit\AuditLogger;
use ChitChat\Config;
use ChitChat\Http\ApiException;
use ChitChat\Http\RateLimiter;
use ChitChat\Policy\PolicyService;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class AuthService
{
    private readonly UserRepository $users;
    private readonly AuditLogger $audit;
    private readonly RateLimiter $rateLimiter;

    public function __construct(
        private readonly PDO $pdo,
        private readonly Config $config,
    ) {
        $this->users = new UserRepository($pdo);
        $this->audit = new AuditLogger($pdo);
        $this->rateLimiter = new RateLimiter($pdo, $config->rateLimits);
    }

    public function register(
        string $usernameInput,
        #[\SensitiveParameter] string $password,
        string $ipAddress,
        ?string $birthDate = null,
        mixed $acceptedRulesVersion = null,
    ): AuthenticatedUser {
        return $this->createAccount($usernameInput, $password, $ipAddress, $birthDate, null, $acceptedRulesVersion);
    }

    /** @return array{user:AuthenticatedUser,recovery_key:string} */
    public function registerWithRecoveryKey(
        string $usernameInput,
        #[\SensitiveParameter] string $password,
        string $ipAddress,
        ?string $birthDate = null,
        mixed $acceptedRulesVersion = null,
    ): array {
        $key = null;
        $user = $this->createAccount($usernameInput, $password, $ipAddress, $birthDate, null, $acceptedRulesVersion, $key);
        if ($key === null) {
            throw new RuntimeException('Registration returned no recovery key.');
        }
        return ['user' => $user, 'recovery_key' => $key];
    }

    /**
     * Creates an account that signs in with Google or Twitch and has no
     * password until its owner sets one.
     */
    public function registerWithProvider(
        string $usernameInput,
        string $provider,
        string $subject,
        string $ipAddress,
        ?string $birthDate = null,
        mixed $acceptedRulesVersion = null,
        bool $uploadsGrant = false,
    ): AuthenticatedUser {
        return $this->createAccount($usernameInput, null, $ipAddress, $birthDate, [
            'provider' => $provider,
            'subject' => $subject,
        ], $acceptedRulesVersion, providerUploadsGrant: $uploadsGrant);
    }

    /** Account creation can share the native continuation's consume transaction. */
    public function registerWithProviderInTransaction(
        string $usernameInput, string $provider, string $subject, string $ipAddress,
        ?string $birthDate = null, mixed $acceptedRulesVersion = null, bool $uploadsGrant = false,
    ): AuthenticatedUser {
        if (!$this->pdo->inTransaction()) throw new RuntimeException('Provider registration requires an outer transaction.');
        return $this->createAccount($usernameInput, null, $ipAddress, $birthDate,
            ['provider' => $provider, 'subject' => $subject], $acceptedRulesVersion, ownTransaction: false,
            providerUploadsGrant: $uploadsGrant);
    }

    /** @param ?array{provider:string, subject:string} $identity */
    private function createAccount(
        string $usernameInput,
        #[\SensitiveParameter] ?string $password,
        string $ipAddress,
        ?string $birthDate,
        ?array $identity,
        mixed $acceptedRulesVersion,
        #[\SensitiveParameter] ?string &$issuedRecoveryKey = null,
        bool $ownTransaction = true,
        // The sign-up token's upload grant (#496); only a provider that passes grants sets it.
        bool $providerUploadsGrant = false,
    ): AuthenticatedUser {
        (new LockdownService($this->pdo))->assertOpen();
        $username = Username::display($usernameInput);
        $canonical = Username::canonical($usernameInput);
        UsernameClaims::assertNotPlaceholder($username);
        $normalizedBirthDate = BirthDate::normalize($birthDate);
        if ($password !== null) {
            PasswordPolicy::validate($password, $username);
        }

        $userId = null;
        if ($ownTransaction) $this->pdo->beginTransaction();
        elseif (!$this->pdo->inTransaction()) throw new RuntimeException('Account creation requires a transaction.');

        try {
            $policies = new PolicyService($this->pdo, $this->config);
            $rulesVersion = $policies->registrationVersion($acceptedRulesVersion);
            $settings = $this->pdo->query(
                'SELECT registration_enabled::int FROM system_settings WHERE id = 1 FOR UPDATE',
            );
            if ($settings === false) {
                throw new RuntimeException('Unable to lock registration settings.');
            }

            $registrationEnabled = $settings->fetchColumn();
            if ($registrationEnabled === false) {
                throw new RuntimeException('System settings are missing.');
            }

            if ((int) $registrationEnabled !== 1) {
                throw new ApiException(403, 'registration_disabled', 'Registration is currently disabled.');
            }

            $countResult = $this->pdo->query("SELECT COUNT(*) FROM users WHERE account_state = 'active' AND account_kind = 'member'");
            if ($countResult === false) {
                throw new RuntimeException('Unable to count users.');
            }
            $isFirstUser = (int) $countResult->fetchColumn() === 0;
            // A name a moderator removed stays unclaimable while reserved (#164).
            $claims = new UsernameClaims($this->pdo);
            $claims->lock($canonical);
            $claims->assertNotReserved($canonical);

            $statement = $this->pdo->prepare(<<<'SQL'
INSERT INTO users (username, username_canonical, password_hash, has_password, birth_date)
VALUES (:username, :canonical, :password_hash, :has_password, :birth_date)
RETURNING id
SQL);
            if ($statement === false) {
                throw new RuntimeException('Unable to prepare user registration.');
            }

            $statement->execute([
                'username' => $username,
                'canonical' => $canonical,
                // Without a password the hash is random and can never match.
                'password_hash' => PasswordHasher::hash($password ?? bin2hex(random_bytes(32))),
                'has_password' => $password === null ? 'false' : 'true',
                'birth_date' => $normalizedBirthDate,
            ]);

            $insertedId = $statement->fetchColumn();
            if ($insertedId === false) {
                throw new RuntimeException('Registration did not return a user ID.');
            }
            $userId = (int) $insertedId;
            $policies->recordAcceptance($userId, $rulesVersion, $ipAddress);
            // While uploads need trust, a new account starts not trusted (#496).
            (new \ChitChat\Upload\UploadTrustService($this->pdo))->decideNewMember($userId);

            if ($isFirstUser) {
                $roleStatement = $this->pdo->prepare(
                    "INSERT INTO user_roles (user_id, role) VALUES (:id, 'super_admin')",
                );
                if ($roleStatement === false) {
                    throw new RuntimeException('Unable to prepare initial role assignment.');
                }
                $roleStatement->execute(['id' => $userId]);
            }

            if ($identity !== null) {
                $identityStatement = $this->pdo->prepare(
                    'INSERT INTO user_identities (user_id, provider, subject, last_used_at) VALUES (:user_id, :provider, :subject, NOW())',
                );
                if ($identityStatement === false) {
                    throw new RuntimeException('Unable to prepare sign-in provider connection.');
                }
                $identityStatement->execute(['user_id' => $userId] + $identity);
                // The sign-up token's answer, held or not, is recorded (#496).
                (new \ChitChat\Upload\UploadTrustService($this->pdo))->recordProviderAtSignUp($userId, $identity['provider'], $providerUploadsGrant);
            }

            if ($password !== null) {
                $issuedRecoveryKey = (new RecoveryKeyService($this->pdo, $this->config))->issueInTransaction($userId)['recovery_key'];
            }

            $this->audit->log(
                actorUserId: $userId,
                action: $isFirstUser ? 'auth.register_first_super_admin' : 'auth.register',
                subjectType: 'user',
                subjectId: (string) $userId,
                metadata: $identity === null
                    ? ['username' => $username]
                    : ['username' => $username, 'provider' => $identity['provider']],
                ipAddress: $ipAddress,
            );

            if ($ownTransaction) $this->pdo->commit();
        } catch (PDOException $exception) {
            if ($ownTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            if ($exception->getCode() === '23505') {
                if (str_contains($exception->getMessage(), 'user_identities')) {
                    throw new ApiException(409, 'identity_taken', 'This sign-in account is already connected to another account here.');
                }
                throw new ApiException(409, 'username_taken', 'That username is already registered.');
            }

            throw $exception;
        } catch (Throwable $exception) {
            if ($ownTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        $user = $this->users->findAuthenticatedById($userId);
        if ($user === null) {
            throw new RuntimeException('Registered user could not be reloaded.');
        }

        return $user;
    }

    public function login(string $usernameInput, #[\SensitiveParameter] string $password, string $ipAddress): AuthenticatedUser
    {
        $user = $this->authenticatePassword($usernameInput, $password, $ipAddress);
        $this->completeLogin($user, $ipAddress);
        return $user;
    }

    public function authenticatePassword(
        string $usernameInput,
        #[\SensitiveParameter] string $password,
        string $ipAddress,
    ): AuthenticatedUser {
        $canonical = Username::canonical($usernameInput);
        $usernamePolicy = $this->config->rateLimitPolicy('login');
        $ipPolicy = $this->config->rateLimitPolicy('login_ip');

        $usernameFailures = $this->failedAttemptCountByUsername($canonical, $usernamePolicy->windowSeconds);
        $ipFailures = $this->failedAttemptCountByIp($ipAddress, $ipPolicy->windowSeconds);

        if ($usernameFailures >= $usernamePolicy->maximumAttempts || $ipFailures >= $ipPolicy->maximumAttempts) {
            $this->rateLimiter->recordDecision('login', false);
            $this->rateLimiter->recordDecision('login_ip', false);
            $windowSeconds = $usernameFailures >= $usernamePolicy->maximumAttempts
                ? $usernamePolicy->windowSeconds
                : $ipPolicy->windowSeconds;
            throw new ApiException(
                429,
                'login_throttled',
                sprintf(
                    'Too many failed login attempts. Try again in up to %d minutes.',
                    max(1, (int) ceil($windowSeconds / 60)),
                ),
                retryAfterSeconds: $this->loginRetryAfterSeconds($canonical, $ipAddress),
            );
        }
        $this->rateLimiter->recordDecision('login', true);
        $this->rateLimiter->recordDecision('login_ip', true);

        $credentials = $this->users->findCredentialsByCanonical($canonical);
        // Always run password_verify, even for a nonexistent account, against a fixed
        // dummy hash so lookup misses and failed verifications take comparable time and
        // the response timing cannot be used to enumerate valid usernames.
        $hashToVerify = $credentials['password_hash'] ?? PasswordPolicy::DUMMY_PASSWORD_HASH;
        $verified = password_verify($password, $hashToVerify);
        if ($credentials === null || !$verified) {
            $this->recordLoginAttempt($canonical, $ipAddress, false, 'invalid_credentials');
            throw new ApiException(401, 'invalid_credentials', 'Invalid username or password.');
        }

        if ($credentials['account_state'] === 'closure_pending') {
            $this->recordLoginAttempt($canonical, $ipAddress, false, 'closure_pending');
            throw new ApiException(
                423,
                'account_closure_pending',
                'This account is scheduled for closure. Use Restore account before the cooling-off deadline.',
            );
        }
        if ($credentials['account_state'] !== 'active') {
            $this->recordLoginAttempt($canonical, $ipAddress, false, 'account_closed');
            throw new ApiException(410, 'account_closed', 'This account has been closed.');
        }

        if ($this->users->activeBan($credentials['id']) !== null) {
            $this->recordLoginAttempt($canonical, $ipAddress, false, 'banned');
            throw new ApiException(403, 'account_banned', 'This account is banned.');
        }

        if (PasswordHasher::needsRehash($credentials['password_hash'])) {
            $statement = $this->pdo->prepare(
                'UPDATE users SET password_hash = :hash, updated_at = NOW() WHERE id = :id',
            );
            if ($statement === false) {
                throw new RuntimeException('Unable to prepare password rehash.');
            }
            $statement->execute([
                'hash' => PasswordHasher::hash($password),
                'id' => $credentials['id'],
            ]);
        }

        $user = $this->users->findAuthenticatedById($credentials['id']);
        if ($user === null) {
            throw new RuntimeException('Authenticated user could not be loaded.');
        }
        // During maintenance lockdown only Super-Administrators get past the password step.
        (new LockdownService($this->pdo))->assertSignInAllowed($user);

        return $user;
    }

    public function completeLogin(AuthenticatedUser $user, string $ipAddress): void
    {
        // Every sign-in path ends here, including MFA and restoration; lockdown may have begun mid-flow.
        (new LockdownService($this->pdo))->assertSignInAllowed($user);
        $current = $this->users->findAuthenticatedById($user->id);
        if (
            $current === null
            || $current->sessionVersion !== $user->sessionVersion
            || $this->users->activeBan($user->id) !== null
        ) {
            throw new ApiException(401, 'authentication_required', 'Authentication is required.');
        }

        $statement = $this->pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = :id');
        if ($statement === false) {
            throw new RuntimeException('Unable to prepare last-login update.');
        }
        $statement->execute(['id' => $user->id]);
        $this->recordLoginAttempt(Username::canonical($user->username), $ipAddress, true, 'success');
    }

    public function changePassword(
        AuthenticatedUser $actor,
        #[\SensitiveParameter] string $currentPassword,
        #[\SensitiveParameter] string $newPassword,
        string $ipAddress,
    ): AuthenticatedUser {
        $this->pdo->beginTransaction();
        try {
            // Recheck both proofs under the same lock as recovery/admin reset.
            // A request authenticated before a reset cannot overwrite it afterwards.
            $statement = $this->pdo->prepare(<<<'SQL'
SELECT username, password_hash, has_password::int AS has_password, session_version
FROM users
WHERE id = :id AND account_state = 'active' AND account_kind = 'member'
FOR NO KEY UPDATE
SQL);
            if ($statement === false) {
                throw new RuntimeException('Unable to lock password account.');
            }
            $statement->execute(['id' => $actor->id]);
            $credentials = $statement->fetch();
            if (!is_array($credentials)) {
                throw new ApiException(404, 'user_not_found', 'User not found.');
            }
            if ((int) $credentials['session_version'] !== $actor->sessionVersion) {
                throw new ApiException(401, 'authentication_required', 'Authentication is required.');
            }
            // Setting a provider-only account's first password keeps the endpoint's step-up requirement.
            $hadPassword = (int) $credentials['has_password'] === 1;
            if ($hadPassword && !password_verify($currentPassword, (string) $credentials['password_hash'])) {
                throw new ApiException(403, 'invalid_current_password', 'The current password is incorrect.');
            }
            PasswordPolicy::validate($newPassword, (string) $credentials['username']);
            $this->users->updatePassword($actor->id, PasswordHasher::hash($newPassword));
            $this->audit->log(
                actorUserId: $actor->id,
                action: $hadPassword ? 'auth.password_changed' : 'auth.password_set',
                subjectType: 'user',
                subjectId: (string) $actor->id,
                metadata: [],
                ipAddress: $ipAddress,
            );
            // Freeze the version whose credential proof was checked, before releasing the lock.
            $user = $this->users->findAuthenticatedById($actor->id);
            if ($user === null) {
                throw new RuntimeException('User could not be reloaded after password change.');
            }
            $this->pdo->commit();
            return $user;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** Remaining delay until both rolling login limits allow another attempt. */
    private function loginRetryAfterSeconds(string $canonical, string $ipAddress): int
    {
        $usernamePolicy = $this->config->rateLimitPolicy('login');
        $ipPolicy = $this->config->rateLimitPolicy('login_ip');
        // The Nth newest failure must expire for a limit of N, even when
        // concurrent requests recorded more than N failures. Use database time
        // for both scopes and round their longest remaining delay upwards.
        $statement = $this->pdo->prepare(<<<'SQL'
WITH limits AS (
    SELECT CAST(:username_seconds AS integer) AS username_seconds,
           CAST(:ip_seconds AS integer) AS ip_seconds
), blocked AS (
    (SELECT created_at, limits.username_seconds AS window_seconds
     FROM login_attempts CROSS JOIN limits
     WHERE successful = FALSE
       AND username_canonical = :username
       AND created_at >= NOW() - make_interval(secs => limits.username_seconds)
     ORDER BY created_at DESC
     OFFSET :username_offset LIMIT 1)
    UNION ALL
    (SELECT created_at, limits.ip_seconds AS window_seconds
     FROM login_attempts CROSS JOIN limits
     WHERE successful = FALSE
       AND ip_address = :ip
       AND created_at >= NOW() - make_interval(secs => limits.ip_seconds)
     ORDER BY created_at DESC
     OFFSET :ip_offset LIMIT 1)
)
SELECT GREATEST(1, CEIL(MAX(EXTRACT(EPOCH FROM created_at - NOW()) + window_seconds)))
FROM blocked
SQL);
        if ($statement === false) {
            throw new RuntimeException('Unable to prepare login retry delay lookup.');
        }
        $statement->bindValue(':username_seconds', $usernamePolicy->windowSeconds, PDO::PARAM_INT);
        $statement->bindValue(':ip_seconds', $ipPolicy->windowSeconds, PDO::PARAM_INT);
        $statement->bindValue(':username', $canonical);
        $statement->bindValue(':ip', $ipAddress);
        $statement->bindValue(':username_offset', $usernamePolicy->maximumAttempts - 1, PDO::PARAM_INT);
        $statement->bindValue(':ip_offset', $ipPolicy->maximumAttempts - 1, PDO::PARAM_INT);
        $statement->execute();

        return max(1, (int) $statement->fetchColumn());
    }

    private function failedAttemptCountByUsername(string $canonical, int $windowSeconds): int
    {
        $statement = $this->pdo->prepare(<<<'SQL'
SELECT COUNT(*)
FROM login_attempts
WHERE successful = FALSE
  AND created_at >= NOW() - make_interval(secs => CAST(:seconds AS double precision))
  AND username_canonical = :username
SQL);
        if ($statement === false) {
            throw new RuntimeException('Unable to prepare login throttle lookup.');
        }

        $statement->execute([
            'seconds' => $windowSeconds,
            'username' => $canonical,
        ]);

        return (int) $statement->fetchColumn();
    }

    private function failedAttemptCountByIp(string $ipAddress, int $windowSeconds): int
    {
        $statement = $this->pdo->prepare(<<<'SQL'
SELECT COUNT(*)
FROM login_attempts
WHERE successful = FALSE
  AND created_at >= NOW() - make_interval(secs => CAST(:seconds AS double precision))
  AND ip_address = :ip
SQL);
        if ($statement === false) {
            throw new RuntimeException('Unable to prepare login throttle lookup.');
        }

        $statement->execute([
            'seconds' => $windowSeconds,
            'ip' => $ipAddress,
        ]);

        return (int) $statement->fetchColumn();
    }

    private function recordLoginAttempt(
        string $canonical,
        string $ipAddress,
        bool $successful,
        string $reason,
    ): void {
        $statement = $this->pdo->prepare(<<<'SQL'
INSERT INTO login_attempts (username_canonical, ip_address, successful, reason)
VALUES (:username, :ip, :successful, :reason)
SQL);
        if ($statement === false) {
            throw new RuntimeException('Unable to prepare login-attempt record.');
        }

        $statement->bindValue(':username', $canonical);
        $statement->bindValue(':ip', $ipAddress);
        $statement->bindValue(':successful', $successful, PDO::PARAM_BOOL);
        $statement->bindValue(':reason', $reason);
        $statement->execute();
    }
}
