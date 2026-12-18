<?php

declare(strict_types=1);
namespace ChitChat;

use ChitChat\Http\RateLimitPolicy;
use ChitChat\Http\RateLimitPolicySet;
use InvalidArgumentException;

final readonly class Config
{
    /** A sign-in unused for this many days ends (#488, #489). */
    public const DEFAULT_SESSION_IDLE_DAYS = 30;

    public RateLimitPolicySet $rateLimits;

    public \ChitChat\Auth\Totp\TotpKeyRing $totpKeyRing;

    /** @var list<array{package:string,sha256_cert_fingerprint:string}> */
    public array $nativeAndroidApps;

    /**
     * @param 'Lax'|'Strict'|'None' $sessionCookieSameSite
     * @param list<array{package:string,sha256_cert_fingerprint:string}> $nativeAndroidApps
     */
    public function __construct(
        public string $environment,
        public bool $debug,
        public string $applicationName,
        public string $applicationVersion,
        public string $databaseHost,
        public int $databasePort,
        public string $databaseName,
        public string $databaseUser,
        public string $databasePassword,
        public string $databaseSslMode,
        public string $sessionName,
        public bool $sessionCookieSecure,
        public string $sessionCookieSameSite,
        public int $loginMaxAttempts,
        public int $loginLockMinutes,
        public int $presenceLeaseSeconds,
        public int $inactivityWarningSeconds,
        public string $attachmentStoragePath,
        public int $attachmentMaxBytes,
        public bool $directMessageInspectionEnabled = true,
        public string $directMessageInspectionRole = 'super_admin',
        public bool $messageRevisionReviewEnabled = false,
        public string $messageRevisionReviewRole = 'super_admin',
        public int $sseConnectionLeaseSeconds = 40,
        public string $metricsBearerToken = '',
        public int $maintenanceMaxAgeHours = 26,
        public int $privilegedStepUpMaxAgeSeconds = 600,
        ?RateLimitPolicySet $rateLimits = null,
        public string $webauthnRpId = '',
        public string $webauthnOrigin = '',
        public int $webauthnChallengeTtlSeconds = 300,
        public int $mfaPendingLoginTtlSeconds = 300,
        public string $webPushVapidPublicKey = '',
        public string $webPushVapidPrivateKey = '',
        public string $webPushVapidSubject = '',
        public int $registrationMinimumFillSeconds = 3,
        public int $registrationProofOfWorkBits = 16,
        /**
         * Configured sign-in providers by name, each with client_id,
         * client_secret, and endpoint_override (empty outside tests).
         *
         * @var array<string, array{client_id:string, client_secret:string, endpoint_override:string}>
         */
        public array $oidcProviders = [],
        /** Public origin the providers redirect back to, e.g. https://chat.example.org. */
        public string $oidcRedirectOrigin = '',
        /** Canonical public installation origin, independent of enabled auth providers. */
        public string $applicationOrigin = '',
        /** @var list<array{origin:string,cidrs:list<string>}> */
        public array $webPushPrivateProviders = [],
        public string $webPushDnsResolvConf = '/etc/resolv.conf',
        array $nativeAndroidApps = [],
        ?\ChitChat\Auth\Totp\TotpKeyRing $totpKeyRing = null,
        /** A sign-in unused for this many days ends: PHP's session.gc_maxlifetime (#488). */
        public int $sessionIdleDays = self::DEFAULT_SESSION_IDLE_DAYS,
        /** Bearer secret for operator/report-counts.php (#497); empty = the endpoint doesn't exist. */
        public string $operatorApiToken = '',
        // The one sign-in provider the operator token may ask about (#497 review).
        public string $operatorApiProvider = '',
    ) {
        if ($this->databasePort < 1 || $this->databasePort > 65535) {
            throw new InvalidArgumentException('DB_PORT must be between 1 and 65535.');
        }
        if ($this->loginMaxAttempts < 1) {
            throw new InvalidArgumentException('LOGIN_MAX_ATTEMPTS must be at least 1.');
        }
        if ($this->loginLockMinutes < 1) {
            throw new InvalidArgumentException('LOGIN_LOCK_MINUTES must be at least 1.');
        }
        if ($this->presenceLeaseSeconds < 30 || $this->presenceLeaseSeconds > 300) {
            throw new InvalidArgumentException('PRESENCE_LEASE_SECONDS must be between 30 and 300.');
        }
        if ($this->inactivityWarningSeconds < 10 || $this->inactivityWarningSeconds > 3600) {
            throw new InvalidArgumentException('INACTIVITY_WARNING_SECONDS must be between 10 and 3600.');
        }
        if ($this->attachmentMaxBytes < 1024 || $this->attachmentMaxBytes > 104_857_600) {
            throw new InvalidArgumentException('ATTACHMENT_MAX_BYTES must be between 1024 and 104857600.');
        }
        if ($this->registrationMinimumFillSeconds < 0 || $this->registrationMinimumFillSeconds > 60) {
            throw new InvalidArgumentException('REGISTRATION_MIN_FILL_SECONDS must be between 0 and 60.');
        }
        if ($this->registrationProofOfWorkBits < 0 || $this->registrationProofOfWorkBits > 22) {
            throw new InvalidArgumentException('REGISTRATION_PROOF_OF_WORK_BITS must be between 0 and 22.');
        }
        if ($this->sseConnectionLeaseSeconds < 20 || $this->sseConnectionLeaseSeconds > 300) {
            throw new InvalidArgumentException('SSE_CONNECTION_LEASE_SECONDS must be between 20 and 300.');
        }
        if ($this->metricsBearerToken !== '' && strlen($this->metricsBearerToken) < 24) {
            throw new InvalidArgumentException('METRICS_BEARER_TOKEN must contain at least 24 characters when enabled.');
        }
        if ($this->operatorApiToken !== '') {
            if (strlen($this->operatorApiToken) < 32) {
                throw new InvalidArgumentException('OPERATOR_API_TOKEN must contain at least 32 characters when enabled.');
            }
            if (preg_match('/^[\x21-\x7E]+$/D', $this->operatorApiToken) !== 1) {
                throw new InvalidArgumentException('OPERATOR_API_TOKEN must contain only printable ASCII characters without spaces.');
            }
            if (!array_key_exists($this->operatorApiProvider, $this->oidcProviders)) {
                throw new InvalidArgumentException('OPERATOR_API_PROVIDER must name a configured sign-in provider when OPERATOR_API_TOKEN is set.');
            }
        }
        if ($this->maintenanceMaxAgeHours < 1 || $this->maintenanceMaxAgeHours > 720) {
            throw new InvalidArgumentException('MAINTENANCE_MAX_AGE_HOURS must be between 1 and 720.');
        }
        if ($this->privilegedStepUpMaxAgeSeconds < 60 || $this->privilegedStepUpMaxAgeSeconds > 3600) {
            throw new InvalidArgumentException('PRIVILEGED_STEP_UP_MAX_AGE_SECONDS must be between 60 and 3600.');
        }
        if ($this->webauthnChallengeTtlSeconds < 60 || $this->webauthnChallengeTtlSeconds > 600) {
            throw new InvalidArgumentException('WEBAUTHN_CHALLENGE_TTL_SECONDS must be between 60 and 600.');
        }
        if ($this->mfaPendingLoginTtlSeconds < 60 || $this->mfaPendingLoginTtlSeconds > 900) {
            throw new InvalidArgumentException('MFA_PENDING_LOGIN_TTL_SECONDS must be between 60 and 900.');
        }
        if ($this->sessionIdleDays < 1 || $this->sessionIdleDays > 365) {
            throw new InvalidArgumentException('SESSION_IDLE_DAYS must be between 1 and 365.');
        }
        if (!self::isAbsolutePath($this->attachmentStoragePath)) {
            throw new InvalidArgumentException('ATTACHMENT_STORAGE_PATH must be an absolute path.');
        }
        $storagePath = self::normalizePath($this->attachmentStoragePath);
        $publicPath = self::normalizePath(dirname(__DIR__) . '/public');
        if ($storagePath === $publicPath || str_starts_with($storagePath, $publicPath . '/')) {
            throw new InvalidArgumentException('ATTACHMENT_STORAGE_PATH must be outside the public web root.');
        }
        if (!in_array($this->directMessageInspectionRole, ['super_admin', 'admin'], true)) {
            throw new InvalidArgumentException('DM_ADMIN_INSPECTION_ROLE must be super_admin or admin.');
        }
        if (!in_array($this->messageRevisionReviewRole, ['super_admin', 'admin'], true)) {
            throw new InvalidArgumentException('MESSAGE_REVISION_REVIEW_ROLE must be super_admin or admin.');
        }
        if ($this->sessionCookieSameSite === 'None' && !$this->sessionCookieSecure) {
            throw new InvalidArgumentException('SameSite=None requires a secure session cookie.');
        }
        foreach ([$this->databaseHost, $this->databaseName, $this->databaseUser, $this->sessionName] as $required) {
            if ($required === '') {
                throw new InvalidArgumentException('Required application configuration is missing.');
            }
        }
        $this->totpKeyRing = $totpKeyRing ?? \ChitChat\Auth\Totp\TotpKeyRing::fromJson('{}', '');
        $this->nativeAndroidApps = \ChitChat\Auth\NativeAndroidApps::normalize($nativeAndroidApps);
        $this->validateApplicationOrigin();
        $this->validateWebAuthnConfiguration();
        $this->validateWebPushConfiguration();
        new \ChitChat\WebPush\PushAddressPolicy($this->webPushPrivateProviders);
        if ($this->webPushDnsResolvConf !== '/etc/resolv.conf'
            && (!is_file($this->webPushDnsResolvConf) || !is_readable($this->webPushDnsResolvConf))) {
            throw new InvalidArgumentException('WEB_PUSH_DNS_RESOLV_CONF must be a readable file.');
        }
        $this->rateLimits = $rateLimits ?? RateLimitPolicySet::defaults(
            $this->loginMaxAttempts,
            $this->loginLockMinutes * 60,
        );
    }

    public static function fromEnvironment(): self
    {
        $loginMaxAttempts = self::envInt('LOGIN_MAX_ATTEMPTS', 10);
        $loginLockMinutes = self::envInt('LOGIN_LOCK_MINUTES', 15);
        return new self(
            environment: self::env('APP_ENV', 'production'),
            debug: self::envBool('APP_DEBUG', false),
            applicationName: self::env('APP_NAME', 'ChitChat'),
            applicationVersion: self::env('APP_VERSION', '3.26.0'),
            databaseHost: self::env('DB_HOST', '127.0.0.1'),
            databasePort: self::envInt('DB_PORT', 5432),
            databaseName: self::env('DB_NAME', 'chitchat'),
            databaseUser: self::env('DB_USER', 'chitchat'),
            databasePassword: self::env('DB_PASSWORD', ''),
            databaseSslMode: self::env('DB_SSLMODE', 'prefer'),
            sessionName: self::env('SESSION_NAME', 'CHITCHATSESSID'),
            sessionCookieSecure: self::envBool('SESSION_COOKIE_SECURE', true),
            sessionCookieSameSite: self::envSameSite('SESSION_COOKIE_SAMESITE', 'Lax'),
            loginMaxAttempts: $loginMaxAttempts,
            loginLockMinutes: $loginLockMinutes,
            presenceLeaseSeconds: self::envInt('PRESENCE_LEASE_SECONDS', 45),
            inactivityWarningSeconds: self::envInt('INACTIVITY_WARNING_SECONDS', 60),
            attachmentStoragePath: self::env('ATTACHMENT_STORAGE_PATH', dirname(__DIR__) . '/var/uploads'),
            attachmentMaxBytes: self::envInt('ATTACHMENT_MAX_BYTES', 10_485_760),
            directMessageInspectionEnabled: self::envBool('DM_ADMIN_INSPECTION_ENABLED', true),
            directMessageInspectionRole: self::envAdministrativeRole('DM_ADMIN_INSPECTION_ROLE', 'super_admin'),
            messageRevisionReviewEnabled: self::envBool('MESSAGE_REVISION_REVIEW_ENABLED', false),
            messageRevisionReviewRole: self::envAdministrativeRole('MESSAGE_REVISION_REVIEW_ROLE', 'super_admin'),
            sseConnectionLeaseSeconds: self::envInt('SSE_CONNECTION_LEASE_SECONDS', 40),
            metricsBearerToken: self::env('METRICS_BEARER_TOKEN', ''),
            maintenanceMaxAgeHours: self::envInt('MAINTENANCE_MAX_AGE_HOURS', 26),
            privilegedStepUpMaxAgeSeconds: self::envInt('PRIVILEGED_STEP_UP_MAX_AGE_SECONDS', 600),
            rateLimits: RateLimitPolicySet::fromEnvironment(
                $loginMaxAttempts,
                $loginLockMinutes * 60,
            ),
            webauthnRpId: strtolower(self::env('WEBAUTHN_RP_ID', '')),
            webauthnOrigin: self::normalizeOrigin(self::env('WEBAUTHN_ORIGIN', '')),
            webauthnChallengeTtlSeconds: self::envInt('WEBAUTHN_CHALLENGE_TTL_SECONDS', 300),
            mfaPendingLoginTtlSeconds: self::envInt('MFA_PENDING_LOGIN_TTL_SECONDS', 300),
            webPushVapidPublicKey: self::env('WEB_PUSH_VAPID_PUBLIC_KEY', ''),
            webPushVapidPrivateKey: self::env('WEB_PUSH_VAPID_PRIVATE_KEY', ''),
            webPushVapidSubject: self::env('WEB_PUSH_VAPID_SUBJECT', ''),
            registrationMinimumFillSeconds: self::envInt('REGISTRATION_MIN_FILL_SECONDS', 3),
            registrationProofOfWorkBits: self::envInt('REGISTRATION_PROOF_OF_WORK_BITS', 16),
            oidcProviders: self::oidcProviders(self::env('APP_ENV', 'production')),
            oidcRedirectOrigin: self::normalizeOrigin(self::env('OIDC_REDIRECT_ORIGIN', self::env('WEBAUTHN_ORIGIN', ''))),
            applicationOrigin: self::normalizeOrigin(self::env('APP_ORIGIN', '')),
            webPushPrivateProviders: \ChitChat\WebPush\PushAddressPolicy::fromJson(self::env('WEB_PUSH_PRIVATE_PROVIDERS', '[]')),
            webPushDnsResolvConf: self::pushDnsResolvConf(),
            nativeAndroidApps: \ChitChat\Auth\NativeAndroidApps::fromJson(self::env('NATIVE_ANDROID_APPS', '[]')),
            totpKeyRing: \ChitChat\Auth\Totp\TotpKeyRing::fromConfiguration(
                self::env('TOTP_ENCRYPTION_KEYS', '{}'), self::env('TOTP_ACTIVE_KEY_ID', ''),
            ),
            sessionIdleDays: self::envInt('SESSION_IDLE_DAYS', self::DEFAULT_SESSION_IDLE_DAYS),
            operatorApiToken: self::env('OPERATOR_API_TOKEN', ''),
            operatorApiProvider: self::env('OPERATOR_API_PROVIDER', ''),
        );
    }

    /**
     * NETWORK XXIII, Google and Twitch sign-in, each enabled only when both its client ID
     * and secret are set. An endpoint override (for a local mock provider)
     * is refused outside development and test environments.
     *
     * @return array<string, array{client_id:string, client_secret:string, endpoint_override:string}>
     */
    private static function oidcProviders(string $environment): array
    {
        $providers = [];
        // This order is the order of the sign-in buttons everywhere, the native
        // app's sign_in_providers included. The central login comes first: the
        // owner's standard for every NETWORK XXIII service (#441).
        foreach (['networkxxiii', 'google', 'twitch'] as $name) {
            $prefix = strtoupper($name) . '_OIDC_';
            $clientId = self::env($prefix . 'CLIENT_ID', '');
            $clientSecret = self::env($prefix . 'CLIENT_SECRET', '');
            $override = rtrim(self::env('OIDC_' . strtoupper($name) . '_ENDPOINT_OVERRIDE', ''), '/');
            if ($override !== '' && !in_array($environment, ['development', 'test'], true)) {
                throw new InvalidArgumentException('OIDC_' . strtoupper($name) . '_ENDPOINT_OVERRIDE is only allowed in development and test environments.');
            }
            if ($clientId === '' || $clientSecret === '') {
                continue;
            }
            $providers[$name] = [
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'endpoint_override' => $override,
            ];
        }

        return $providers;
    }

    private static function pushDnsResolvConf(): string
    {
        $override = self::env('WEB_PUSH_DNS_RESOLV_CONF', '');
        // An absent Unix default on Windows disables hostname validation, not the
        // application or literal-IP endpoints. An explicit override must be usable.
        if ($override === '') {
            return '/etc/resolv.conf';
        }
        if (!is_file($override) || !is_readable($override)) {
            throw new InvalidArgumentException('WEB_PUSH_DNS_RESOLV_CONF must be a readable file.');
        }
        return $override;
    }
    public function oidcEnabled(): bool
    {
        return $this->oidcProviders !== [] && $this->oidcRedirectOrigin !== '';
    }

    public function rateLimitPolicy(string $name): RateLimitPolicy
    {
        return $this->rateLimits->get($name);
    }

    public function webauthnEnabled(): bool
    {
        return $this->webauthnRpId !== '' && $this->webauthnOrigin !== '';
    }

    public function webPushEnabled(): bool
    {
        return $this->webPushVapidPublicKey !== '' && $this->webPushVapidPrivateKey !== '';
    }

    public static function loadEnvFile(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            return;
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);
            if ($key === '' || getenv($key) !== false) {
                continue;
            }
            if (strlen($value) >= 2) {
                $first = $value[0];
                $last = $value[strlen($value) - 1];
                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, -1);
                }
            }
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
    }

    private function validateApplicationOrigin(): void
    {
        if ($this->applicationOrigin === '') {
            return;
        }
        $parts = parse_url($this->applicationOrigin);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])
            || preg_match('/[\x00-\x20\x7f]/', $this->applicationOrigin) === 1) {
            throw new InvalidArgumentException('APP_ORIGIN must be an absolute origin without whitespace.');
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $localDevelopment = in_array($this->environment, ['development', 'test'], true)
            && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
        if ($scheme !== 'https' && !($scheme === 'http' && $localDevelopment)) {
            throw new InvalidArgumentException('APP_ORIGIN must use HTTPS except for local development or tests.');
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')
            || (isset($parts['port']) && $parts['port'] < 1)) {
            throw new InvalidArgumentException('APP_ORIGIN must contain only scheme, host, and optional port.');
        }
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) === false
            && preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/D', $host) !== 1) {
            throw new InvalidArgumentException('APP_ORIGIN must have a valid DNS host or IP address.');
        }
    }

    private function validateWebAuthnConfiguration(): void
    {
        if (($this->webauthnRpId === '') !== ($this->webauthnOrigin === '')) {
            throw new InvalidArgumentException('WEBAUTHN_RP_ID and WEBAUTHN_ORIGIN must be configured together.');
        }
        if (!$this->webauthnEnabled()) {
            return;
        }
        if (
            strlen($this->webauthnRpId) > 253
            || preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/D', $this->webauthnRpId) !== 1
        ) {
            throw new InvalidArgumentException('WEBAUTHN_RP_ID must be a lowercase DNS domain without scheme or port.');
        }
        $parts = parse_url($this->webauthnOrigin);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new InvalidArgumentException('WEBAUTHN_ORIGIN must be an absolute origin.');
        }
        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        $localDevelopment = in_array($this->environment, ['development', 'test'], true)
            && in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if ($scheme !== 'https' && !($scheme === 'http' && $localDevelopment)) {
            throw new InvalidArgumentException('WEBAUTHN_ORIGIN must use HTTPS except for local development or tests.');
        }
        if (
            isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')
        ) {
            throw new InvalidArgumentException('WEBAUTHN_ORIGIN must contain only scheme, host, and optional port.');
        }
        if ($host !== $this->webauthnRpId && !str_ends_with($host, '.' . $this->webauthnRpId)) {
            throw new InvalidArgumentException('WEBAUTHN_ORIGIN host must equal or be a subdomain of WEBAUTHN_RP_ID.');
        }
    }

    private function validateWebPushConfiguration(): void
    {
        if (($this->webPushVapidPublicKey === '') !== ($this->webPushVapidPrivateKey === '')) {
            throw new InvalidArgumentException('WEB_PUSH_VAPID_PUBLIC_KEY and WEB_PUSH_VAPID_PRIVATE_KEY must be configured together.');
        }
        if (!$this->webPushEnabled()) {
            return;
        }
        if ($this->webPushVapidSubject === '') {
            throw new InvalidArgumentException('WEB_PUSH_VAPID_SUBJECT is required when Web Push is configured.');
        }
        if (
            !str_starts_with($this->webPushVapidSubject, 'mailto:')
            && !str_starts_with($this->webPushVapidSubject, 'https://')
        ) {
            throw new InvalidArgumentException('WEB_PUSH_VAPID_SUBJECT must be a mailto: address or an https: URL.');
        }
    }

    private static function env(string $name, string $default): string
    {
        $value = getenv($name);
        return $value === false ? $default : trim($value);
    }

    /**
     * Lowercase the scheme/host and drop an explicit default port, matching
     * how browsers report `clientDataJSON.origin` during WebAuthn ceremonies,
     * so a differently-cased or explicitly-default-ported WEBAUTHN_ORIGIN
     * does not silently fail every passkey ceremony via strict string
     * comparison. Any other component (user, pass, path, query, fragment) is
     * preserved verbatim so the existing shape validation still rejects it.
     */
    private static function normalizeOrigin(string $origin): string
    {
        $parts = parse_url($origin);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return $origin;
        }

        $scheme = strtolower($parts['scheme']);
        $result = $scheme . '://';
        if (isset($parts['user'])) {
            $result .= $parts['user'];
            if (isset($parts['pass'])) {
                $result .= ':' . $parts['pass'];
            }
            $result .= '@';
        }
        $result .= strtolower($parts['host']);

        $defaultPort = match ($scheme) {
            'https' => 443,
            'http' => 80,
            default => null,
        };
        if (isset($parts['port']) && $parts['port'] !== $defaultPort) {
            $result .= ':' . $parts['port'];
        }
        // An origin has no path: "https://chat.example.org/" is the same origin, and keeping the
        // slash would give "//" wherever a path is appended (#506). Any other path stays, for the
        // validation to refuse.
        if (isset($parts['path']) && $parts['path'] !== '/') {
            $result .= $parts['path'];
        }
        if (isset($parts['query'])) {
            $result .= '?' . $parts['query'];
        }
        if (isset($parts['fragment'])) {
            $result .= '#' . $parts['fragment'];
        }

        return $result;
    }

    private static function envInt(string $name, int $default): int
    {
        $value = getenv($name);
        if ($value === false || trim($value) === '') {
            return $default;
        }
        if (filter_var($value, FILTER_VALIDATE_INT) === false) {
            throw new InvalidArgumentException($name . ' must be an integer.');
        }
        return (int) $value;
    }

    private static function envBool(string $name, bool $default): bool
    {
        $value = getenv($name);
        if ($value === false || trim($value) === '') {
            return $default;
        }
        return match (strtolower(trim($value))) {
            '1', 'true', 'yes', 'on' => true,
            '0', 'false', 'no', 'off' => false,
            default => throw new InvalidArgumentException($name . ' must be a boolean value.'),
        };
    }

    /** @return 'Lax'|'Strict'|'None' */
    private static function envSameSite(string $name, string $default): string
    {
        $value = ucfirst(strtolower(self::env($name, $default)));
        if (!in_array($value, ['Lax', 'Strict', 'None'], true)) {
            throw new InvalidArgumentException($name . ' must be Lax, Strict, or None.');
        }
        return $value;
    }

    /** @return 'super_admin'|'admin' */
    private static function envAdministrativeRole(string $name, string $default): string
    {
        $value = strtolower(self::env($name, $default));
        if (!in_array($value, ['super_admin', 'admin'], true)) {
            throw new InvalidArgumentException($name . ' must be super_admin or admin.');
        }
        return $value;
    }

    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || preg_match('/\A[A-Za-z]:[\\\\\/]/', $path) === 1
            || str_starts_with($path, '\\\\');
    }

    private static function normalizePath(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }
}
