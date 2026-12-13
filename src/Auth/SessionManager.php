<?php

declare(strict_types=1);
namespace ChitChat\Auth;

use ChitChat\Config;
use ChitChat\Http\ApiException;
use DateTimeImmutable;

final class SessionManager
{
    private const STEP_UP_METHODS = ['password', 'passkey', 'totp', 'recovery_code', 'google', 'twitch', 'networkxxiii'];
    private const MFA_FLOWS = ['login', 'restore'];

    /** At most one log line per request when the host pins another lifetime. */
    private static bool $lifetimeMismatchLogged = false;

    /** The configured idle period, recorded by start() for the login registry's expiry stamps. */
    private static ?int $idleSeconds = null;

    /** SESSION_IDLE_DAYS in seconds: what start() recorded, or the default before any start(). */
    public static function idleSeconds(): int
    {
        return self::$idleSeconds ?? Config::DEFAULT_SESSION_IDLE_DAYS * 86_400;
    }

    /**
     * A pool's php_admin_value pin can't be overridden by ini_set(). The message names only
     * the two values, never session data.
     */
    public static function lifetimeMismatch(string $configured, string|false $effective): ?string
    {
        if ($effective === $configured) {
            return null;
        }
        return sprintf(
            'ChitChat: session.gc_maxlifetime is %s, not the %s seconds SESSION_IDLE_DAYS asks for; '
            . 'the host pins it (php_admin_value?). See INSTALL.md, PHP sessions.',
            $effective === false ? 'unavailable' : $effective,
            $configured,
        );
    }

    public static function start(Config $config): void
    {
        self::$idleSeconds = $config->sessionIdleDays * 86_400;
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        session_name($config->sessionName);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_secure', $config->sessionCookieSecure ? '1' : '0');
        ini_set('session.cookie_samesite', $config->sessionCookieSameSite);
        // php.ini's default (1440 s) would be an accidental 24-minute idle timeout (#488). A request that
        // opens the session (API requests; not page loads, health or static files) renews one with data.
        $lifetime = (string) self::$idleSeconds;
        ini_set('session.gc_maxlifetime', $lifetime);
        $mismatch = self::lifetimeMismatch($lifetime, ini_get('session.gc_maxlifetime'));
        if ($mismatch !== null && !self::$lifetimeMismatchLogged) {
            self::$lifetimeMismatchLogged = true;
            error_log($mismatch);
        }
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $config->sessionCookieSecure,
            'httponly' => true,
            'samesite' => $config->sessionCookieSameSite,
        ]);
        if (!session_start()) {
            throw new ApiException(500, 'session_unavailable', 'Unable to start the session.');
        }
    }

    public static function csrfToken(): string
    {
        $token = $_SESSION['csrf_token'] ?? null;
        if (!is_string($token) || strlen($token) !== 64) {
            $token = bin2hex(random_bytes(32));
            $_SESSION['csrf_token'] = $token;
        }
        return $token;
    }

    public static function requireCsrf(string $providedToken): void
    {
        if ($providedToken === '' || !hash_equals(self::csrfToken(), $providedToken)) {
            throw new ApiException(403, 'csrf_failed', 'The CSRF token is missing or invalid.');
        }
    }

    public static function login(AuthenticatedUser $user, IssuedLogin $login, bool $preserveNativeBinding = false): void
    {
        if ($login->userId !== $user->id || $login->sessionVersion !== $user->sessionVersion) {
            throw new ApiException(500, 'session_unavailable', 'The issued sign-in does not match this account.');
        }
        if (!$preserveNativeBinding) \ChitChat\Auth\NativeAuth\NativeAuthSession::invalidate();
        self::rotateSessionIdentifier();
        $_SESSION['auth'] = [
            'user_id' => $user->id,
            'session_version' => $user->sessionVersion,
            'authenticated_at' => time(),
            'push_token' => $login->token,
            'login_session_id' => $login->id,
        ];
        unset($_SESSION['pending_mfa'], $_SESSION['privileged_step_up'], $_SESSION['webauthn_ceremony'],
            $_SESSION['pending_password_reset'], $_SESSION['password_reset_challenge']);
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    /** @return array{id:string,user_id:int,version:int,hash:string}|null */
    public static function loginBinding(): ?array
    {
        $auth = $_SESSION['auth'] ?? null;
        if (!is_array($auth) || !is_int($auth['user_id'] ?? null) || !is_int($auth['session_version'] ?? null)
            || !is_string($auth['login_session_id'] ?? null) || !is_string($auth['push_token'] ?? null)
            || preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $auth['login_session_id']) !== 1
            || preg_match('/\A[0-9a-f]{64}\z/D', $auth['push_token']) !== 1) return null;
        return ['id' => $auth['login_session_id'], 'user_id' => $auth['user_id'],
            'version' => $auth['session_version'], 'hash' => hash('sha256', $auth['push_token'])];
    }

    /** A proved login may replace a holder captured before primary authentication cleared auth.
     * @return array{id:string,user_id:int,hash:string}|null
     */
    public static function replacedLoginBinding(): ?array
    {
        $current = self::loginBinding();
        if ($current !== null) return ['id' => $current['id'], 'user_id' => $current['user_id'], 'hash' => $current['hash']];
        $pending = $_SESSION['pending_mfa'] ?? null;
        $old = is_array($pending) ? ($pending['replaced_login'] ?? null) : null;
        if (!is_array($old) || !is_string($old['id'] ?? null) || !is_int($old['user_id'] ?? null)
            || $old['user_id'] < 1 || !is_string($old['hash'] ?? null)
            || preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $old['id']) !== 1
            || preg_match('/\A[0-9a-f]{64}\z/D', $old['hash']) !== 1) return null;
        return ['id' => $old['id'], 'user_id' => $old['user_id'], 'hash' => $old['hash']];
    }

    /** Server-only binding. A legacy or damaged session never creates a new credential. */
    public static function pushBindingHash(): string
    {
        return self::loginBinding()['hash']
            ?? throw new ApiException(401, 'authentication_required', 'Sign in before managing push.');
    }

    public static function beginPasswordReset(
        AuthenticatedUser $user,
        #[\SensitiveParameter] string $passwordHash,
        string $keyGeneration,
        string $ipAddress,
        int $ttlSeconds,
    ): void {
        \ChitChat\Auth\NativeAuth\NativeAuthSession::invalidate();
        self::rotateSessionIdentifier();
        unset($_SESSION['auth'], $_SESSION['pending_mfa'], $_SESSION['privileged_step_up'],
            $_SESSION['webauthn_ceremony'], $_SESSION['password_reset_challenge']);
        $_SESSION['pending_password_reset'] = [
            'user_id' => $user->id, 'session_version' => $user->sessionVersion,
            'password_hash' => $passwordHash, 'key_generation' => $keyGeneration,
            'ip_address' => $ipAddress, 'expires_at' => time() + $ttlSeconds,
        ];
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    /** @return array{user_id:int,session_version:int,password_hash:string,key_generation:string,ip_address:string,expires_at:int} */
    public static function pendingPasswordReset(): array
    {
        $state = $_SESSION['pending_password_reset'] ?? null;
        if (!is_array($state)
            || !is_int($state['user_id'] ?? null) || $state['user_id'] < 1
            || !is_int($state['session_version'] ?? null)
            || !is_string($state['password_hash'] ?? null)
            || password_get_info($state['password_hash'])['algo'] === null
            || !is_string($state['key_generation'] ?? null)
            || preg_match('/\A[0-9a-f]{32}\z/D', $state['key_generation']) !== 1
            || !is_string($state['ip_address'] ?? null)
            || !is_int($state['expires_at'] ?? null) || $state['expires_at'] <= time()) {
            self::clearPendingPasswordReset();
            throw PasswordResetService::failed();
        }
        return [
            'user_id' => $state['user_id'], 'session_version' => $state['session_version'],
            'password_hash' => $state['password_hash'], 'key_generation' => $state['key_generation'],
            'ip_address' => $state['ip_address'], 'expires_at' => $state['expires_at'],
        ];
    }

    public static function clearPendingPasswordReset(): void
    {
        unset($_SESSION['pending_password_reset'], $_SESSION['password_reset_challenge']);
        $ceremony = $_SESSION['webauthn_ceremony'] ?? null;
        if (is_array($ceremony) && ($ceremony['purpose'] ?? null) === 'mfa_password_reset') {
            unset($_SESSION['webauthn_ceremony']);
        }
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    public static function beginMfaLogin(
        AuthenticatedUser $user,
        string $ipAddress,
        int $ttlSeconds,
        string $flow = 'login',
        ?string $nativeTransaction = null,
    ): void {
        if (!in_array($flow, self::MFA_FLOWS, true)) {
            throw new ApiException(500, 'invalid_mfa_flow', 'Unsupported multi-factor sign-in flow.');
        }
        $replaced = self::replacedLoginBinding();
        if ($nativeTransaction === null) {
            \ChitChat\Auth\NativeAuth\NativeAuthSession::invalidate();
        } elseif (\ChitChat\Auth\NativeAuth\NativeAuthSession::nativeHash() === null) {
            throw new ApiException(401, 'native_session_changed', 'Start again from the app.');
        }
        self::rotateSessionIdentifier();
        unset($_SESSION['auth'], $_SESSION['privileged_step_up'], $_SESSION['webauthn_ceremony'],
            $_SESSION['pending_password_reset'], $_SESSION['password_reset_challenge']);
        $_SESSION['pending_mfa'] = [
            'user_id' => $user->id,
            'session_version' => $user->sessionVersion,
            'ip_address' => $ipAddress,
            'flow' => $flow,
            'expires_at' => time() + $ttlSeconds,
            // A revoke by the sign-in provider after this moment stops the attempt (#496).
            'started_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.uP'),
            ...($nativeTransaction === null ? [] : ['native_transaction' => $nativeTransaction]),
            ...($replaced === null ? [] : ['replaced_login' => $replaced]),
        ];
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    public static function pendingMfaUser(UserRepository $users): AuthenticatedUser
    {
        $state = $_SESSION['pending_mfa'] ?? null;
        if (!is_array($state)) {
            throw new ApiException(401, 'mfa_login_required', 'Start sign-in with your username and password first.');
        }
        $userId = $state['user_id'] ?? null;
        $sessionVersion = $state['session_version'] ?? null;
        $expiresAt = $state['expires_at'] ?? null;
        $startedAt = $state['started_at'] ?? null;
        $flow = $state['flow'] ?? null;
        if (
            !is_int($userId)
            || !is_int($sessionVersion)
            || !is_int($expiresAt)
            || !is_string($startedAt)
            || !is_string($flow)
            || !in_array($flow, self::MFA_FLOWS, true)
            || $expiresAt <= time()
        ) {
            self::clearPendingMfa();
            throw new ApiException(401, 'mfa_login_expired', 'The multi-factor sign-in attempt has expired.');
        }
        $user = $flow === 'restore'
            ? $users->findClosurePendingById($userId)
            : $users->findAuthenticatedById($userId);
        if ($user === null || $user->sessionVersion !== $sessionVersion || $users->activeBan($userId) !== null
            || $users->signInsRevokedSince($userId, $startedAt)) {
            self::clearPendingMfa();
            throw new ApiException(401, 'authentication_required', 'Authentication is required.');
        }
        return $user;
    }

    /** @return 'login'|'restore' */
    public static function pendingMfaFlow(): string
    {
        $state = $_SESSION['pending_mfa'] ?? null;
        $flow = is_array($state) ? ($state['flow'] ?? null) : null;
        if (!is_string($flow) || !in_array($flow, self::MFA_FLOWS, true)) {
            throw new ApiException(401, 'mfa_login_required', 'Start sign-in with your username and password first.');
        }
        return $flow;
    }

    /** A native factor is session+transaction bound; ordinary web factors keep their IP pin. */
    public static function assertPendingMfaTransport(string $ipAddress): void
    {
        $state = $_SESSION['pending_mfa'] ?? null;
        $native = is_array($state) ? ($state['native_transaction'] ?? null) : null;
        if (is_string($native)) {
            $context = \ChitChat\Auth\NativeAuth\NativeAuthSession::continuation();
            if ($context !== null && $context['transaction_id'] === $native
                && \ChitChat\Auth\NativeAuth\NativeAuthSession::nativeHash() !== null) return;
        } elseif (hash_equals(self::pendingMfaIpAddress(), $ipAddress)) {
            return;
        }
        self::clearPendingMfa();
        throw new ApiException(401, 'mfa_login_expired', 'The multi-factor sign-in context changed. Start again.');
    }

    /** Rotate a same-account native action without discarding its valid account or binding. */
    public static function rotateForNative(): void
    {
        self::rotateSessionIdentifier();
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    public static function pendingMfaIpAddress(): string
    {
        $state = $_SESSION['pending_mfa'] ?? null;
        $ip = is_array($state) ? ($state['ip_address'] ?? null) : null;
        return is_string($ip) ? $ip : 'unknown';
    }

    public static function clearPendingMfa(): void
    {
        unset($_SESSION['pending_mfa'], $_SESSION['webauthn_ceremony']);
        \ChitChat\Auth\NativeAuth\NativeAuthSession::clearContinuation();
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    public static function beginWebAuthnCeremony(string $purpose, string $challenge, int $userId, int $ttlSeconds): void
    {
        if ($challenge === '' || strlen($challenge) < 16) {
            throw new ApiException(500, 'webauthn_unavailable', 'Unable to create a secure WebAuthn challenge.');
        }
        $_SESSION['webauthn_ceremony'] = [
            'purpose' => $purpose,
            'challenge' => Base64Url::encode($challenge),
            'user_id' => $userId,
            'expires_at' => time() + $ttlSeconds,
        ];
    }

    public static function consumeWebAuthnChallenge(string $purpose, int $userId): string
    {
        $state = $_SESSION['webauthn_ceremony'] ?? null;
        unset($_SESSION['webauthn_ceremony']);
        if (!is_array($state)) {
            throw new ApiException(403, 'webauthn_challenge_missing', 'Start the passkey operation again.');
        }
        $storedPurpose = $state['purpose'] ?? null;
        $encoded = $state['challenge'] ?? null;
        $storedUserId = $state['user_id'] ?? null;
        $expiresAt = $state['expires_at'] ?? null;
        if (
            $storedPurpose !== $purpose
            || !is_string($encoded)
            || $storedUserId !== $userId
            || !is_int($expiresAt)
            || $expiresAt <= time()
        ) {
            throw new ApiException(403, 'webauthn_challenge_expired', 'The passkey operation is invalid or expired.');
        }
        return Base64Url::decode($encoded, 'stored challenge');
    }

    public static function currentUser(UserRepository $users): ?AuthenticatedUser
    {
        $auth = $_SESSION['auth'] ?? null;
        if (!is_array($auth)) {
            return null;
        }
        $userId = $auth['user_id'] ?? null;
        $sessionVersion = $auth['session_version'] ?? null;
        if (!is_int($userId) || !is_int($sessionVersion)) {
            self::clearAuthentication();
            return null;
        }
        $user = $users->findAuthenticatedById($userId);
        if ($user === null || $user->sessionVersion !== $sessionVersion || $users->activeBan($userId) !== null) {
            self::clearAuthentication();
            return null;
        }
        $binding = self::loginBinding();
        $reason = $binding === null ? 'authentication_required' : $users->loginSessions()->invalidReason(
            $user->id, $user->sessionVersion, $binding['id'], $binding['hash'], true);
        if ($reason !== null) {
            self::clearAuthentication();
            if ($reason === 'session_revoked') {
                throw new ApiException(401, 'session_revoked', 'You were signed out from another device. Sign in again.');
            }
            return null;
        }
        // A guest session ends when it idles out or expires, or guest access is switched off.
        if ($user->guest && !$users->touchGuest($user->id, GuestService::IDLE_SECONDS)) {
            self::clearAuthentication();
            return null;
        }
        return $user;
    }

    /** Optional-auth entry points must still be usable when a holder was revoked.
     * currentUser already clears its private state before throwing this one outcome.
     */
    public static function currentUserOrNull(UserRepository $users): ?AuthenticatedUser
    {
        try {
            return self::currentUser($users);
        } catch (ApiException $exception) {
            if ($exception->errorCode !== 'session_revoked') throw $exception;
            return null;
        }
    }

    /**
     * A signed-in account. Guests are refused here, so every endpoint is
     * closed to them unless it opts in with requireUserOrGuest().
     */
    public static function requireUser(UserRepository $users): AuthenticatedUser
    {
        $user = self::requireUserOrGuest($users);
        if ($user->guest) {
            throw new ApiException(403, 'guest_not_allowed', 'Create an account to use this.');
        }
        return $user;
    }

    /** A signed-in account or a guest; for the endpoints guests may use. */
    public static function requireUserOrGuest(UserRepository $users): AuthenticatedUser
    {
        $user = self::currentUser($users);
        if ($user === null) {
            throw new ApiException(401, 'authentication_required', 'Authentication is required.');
        }
        return $user;
    }

    public static function establishPrivilegedStepUp(AuthenticatedUser $user, string $method = 'password'): void
    {
        if (!in_array($method, self::STEP_UP_METHODS, true)) {
            throw new ApiException(500, 'invalid_step_up_method', 'Unsupported privileged authentication method.');
        }
        $_SESSION['privileged_step_up'] = [
            'user_id' => $user->id,
            'session_version' => $user->sessionVersion,
            'mfa_policy_generation' => $user->mfaPolicyGeneration,
            'verified_at' => time(),
            'method' => $method,
        ];
    }

    /** @return array{active:bool,method:?string,verified_at:?string,expires_at:?string,max_age_seconds:int} */
    public static function privilegedStepUpStatus(AuthenticatedUser $user, Config $config): array
    {
        $state = $_SESSION['privileged_step_up'] ?? null;
        if (!is_array($state)) {
            return self::inactivePrivilegedStepUpStatus($config);
        }
        $userId = $state['user_id'] ?? null;
        $sessionVersion = $state['session_version'] ?? null;
        $verifiedAt = $state['verified_at'] ?? null;
        $method = $state['method'] ?? null;
        $now = time();
        if (
            !is_int($userId)
            || !is_int($sessionVersion)
            || !is_int($verifiedAt)
            || !is_string($method)
            || $userId !== $user->id
            || $sessionVersion !== $user->sessionVersion
            || ($state['mfa_policy_generation'] ?? null) !== $user->mfaPolicyGeneration
            || ($user->mfaEnabled && !in_array($method, ['passkey', 'totp', 'recovery_code'], true))
            || !in_array($method, self::STEP_UP_METHODS, true)
            || $verifiedAt > $now
            || $verifiedAt + $config->privilegedStepUpMaxAgeSeconds <= $now
        ) {
            unset($_SESSION['privileged_step_up']);
            return self::inactivePrivilegedStepUpStatus($config);
        }
        $expiresAt = $verifiedAt + $config->privilegedStepUpMaxAgeSeconds;
        return [
            'active' => true,
            'method' => $method,
            'verified_at' => (new DateTimeImmutable('@' . $verifiedAt))->format(DATE_ATOM),
            'expires_at' => (new DateTimeImmutable('@' . $expiresAt))->format(DATE_ATOM),
            'max_age_seconds' => $config->privilegedStepUpMaxAgeSeconds,
        ];
    }

    public static function requirePrivilegedStepUp(AuthenticatedUser $user, Config $config): void
    {
        if (!self::privilegedStepUpStatus($user, $config)['active']) {
            throw new ApiException(
                403,
                'step_up_required',
                'Confirm this sensitive action with your strongest available authentication method.',
            );
        }
    }

    /** @return array{active:false,method:null,verified_at:null,expires_at:null,max_age_seconds:int} */
    private static function inactivePrivilegedStepUpStatus(Config $config): array
    {
        return [
            'active' => false,
            'method' => null,
            'verified_at' => null,
            'expires_at' => null,
            'max_age_seconds' => $config->privilegedStepUpMaxAgeSeconds,
        ];
    }

    private static function clearAuthentication(): void
    {
        \ChitChat\Auth\NativeAuth\NativeAuthSession::invalidate();
        unset(
            $_SESSION['auth'],
            $_SESSION['pending_mfa'],
            $_SESSION['pending_password_reset'],
            $_SESSION['password_reset_challenge'],
            $_SESSION['privileged_step_up'],
            $_SESSION['webauthn_ceremony'],
        );
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            $params = session_get_cookie_params();
            if (ini_get('session.use_cookies')) {
                $sessionName = session_name();
                if ($sessionName === false) {
                    throw new ApiException(500, 'session_unavailable', 'Unable to resolve the session cookie name.');
                }
                setcookie($sessionName, '', [
                    'expires' => time() - 42000,
                    'path' => $params['path'],
                    'domain' => $params['domain'],
                    'secure' => $params['secure'],
                    'httponly' => $params['httponly'],
                    'samesite' => $params['samesite'],
                ]);
            }
            session_destroy();
        }
    }

    private static function rotateSessionIdentifier(): void
    {
        if (!session_regenerate_id(true)) {
            throw new ApiException(500, 'session_unavailable', 'Unable to rotate the session identifier.');
        }
    }
}
