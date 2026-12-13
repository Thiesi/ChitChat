<?php

declare(strict_types=1);

namespace ChitChat\Auth\Oidc;

use ChitChat\Config;
use ChitChat\Http\ApiException;

/**
 * A sign-in provider's OpenID Connect endpoints and this installation's
 * client registration. Endpoints are fixed per provider (no discovery
 * fetch); tests may point them at a local mock through an override that
 * Config allows only in development and test environments.
 */
final readonly class OidcProvider
{
    private const KNOWN = [
        'google' => [
            'label' => 'Google',
            'issuer' => 'https://accounts.google.com',
            'authorization' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token' => 'https://oauth2.googleapis.com/token',
            'jwks' => 'https://www.googleapis.com/oauth2/v3/certs',
        ],
        'twitch' => [
            'label' => 'Twitch',
            'issuer' => 'https://id.twitch.tv/oauth2',
            'authorization' => 'https://id.twitch.tv/oauth2/authorize',
            'token' => 'https://id.twitch.tv/oauth2/token',
            'jwks' => 'https://id.twitch.tv/oauth2/keys',
        ],
        // The NETWORK XXIII central login (Ory Hydra, #441). Copied from its live
        // discovery document (https://login.networkxxiii.de/.well-known/openid-configuration),
        // as read by ops on 2026-12-03. The issuer's trailing slash is part of it.
        'networkxxiii' => [
            'label' => 'NETWORK XXIII',
            'issuer' => 'https://login.networkxxiii.de/',
            'authorization' => 'https://login.networkxxiii.de/oauth2/auth',
            'token' => 'https://login.networkxxiii.de/oauth2/token',
            'jwks' => 'https://login.networkxxiii.de/.well-known/jwks.json',
        ],
    ];

    /**
     * The central login grants access per service and lists an account's grants in
     * this ID-token claim; ChitChat's grant is SERVICE_GRANT (#441).
     */
    private const SERVICE_GRANT_CLAIM = 'nx_services';
    private const SERVICE_GRANT = 'chitchat';
    /** The extra grant that makes an account trusted to upload (#496). */
    private const UPLOAD_GRANT = 'chitchat-uploads';
    /** Providers that pass per-service grants, and so can grant upload trust (#496). */
    private const GRANTING_PROVIDERS = ['networkxxiii'];

    /** @param list<string> $issuers */
    public function __construct(
        public string $name,
        public string $label,
        public string $clientId,
        public string $clientSecret,
        public array $issuers,
        public string $authorizationEndpoint,
        public string $tokenEndpoint,
        public string $jwksUri,
        public ?string $endpointOverride = null,
    ) {
    }

    /** @return array<string, self> the configured providers, by name */
    public static function configured(Config $config): array
    {
        if (!$config->oidcEnabled()) {
            return [];
        }
        $providers = [];
        foreach ($config->oidcProviders as $name => $settings) {
            $known = self::KNOWN[$name] ?? null;
            if ($known === null) {
                continue;
            }
            $override = $settings['endpoint_override'];
            $issuers = $override !== '' ? [$override] : [$known['issuer']];
            if ($name === 'google' && $override === '') {
                // Google issues tokens with either form of its issuer.
                $issuers[] = 'accounts.google.com';
            }
            $providers[$name] = new self(
                name: $name,
                label: $known['label'],
                clientId: $settings['client_id'],
                clientSecret: $settings['client_secret'],
                issuers: $issuers,
                authorizationEndpoint: $override !== '' ? $override . '/authorize' : $known['authorization'],
                tokenEndpoint: $override !== '' ? $override . '/token' : $known['token'],
                jwksUri: $override !== '' ? $override . '/keys' : $known['jwks'],
                endpointOverride: $override !== '' ? $override : null,
            );
        }

        return $providers;
    }

    public static function require(Config $config, string $name): self
    {
        $provider = self::configured($config)[$name] ?? null;
        if ($provider === null) {
            throw new ApiException(404, 'sign_in_provider_unavailable', 'That sign-in provider is not available here.');
        }

        return $provider;
    }

    public static function isKnown(string $name): bool
    {
        return isset(self::KNOWN[$name]);
    }

    /** A known provider's label, or its name for anything else (old rows, say). */
    public static function labelFor(string $name): string
    {
        return self::KNOWN[$name]['label'] ?? $name;
    }

    /** Whether "Use my … picture" can fetch a picture from this provider. */
    public function offersPictures(): bool
    {
        return $this->name !== 'networkxxiii';
    }

    /** Clock skew allowed on both sides of a step-up's auth_time window (#445). */
    public const STEP_UP_AUTH_TIME_SKEW_SECONDS = 60;

    /**
     * Whether a step-up through this provider must report auth_time. Only the central
     * login: asked with prompt=login it signs the person in again, and its auth_time is
     * what shows that (#441). Neither Google's nor Twitch's discovery document lists an
     * auth_time claim, so a step-up through either proves a current provider session for
     * the connected account, not a fresh sign-in (#445).
     */
    public function stepUpRequiresAuthTime(): bool
    {
        return self::requiresStepUpAuthTime($this->name);
    }

    public static function requiresStepUpAuthTime(string $name): bool
    {
        return $name === 'networkxxiii';
    }

    /**
     * The step-up auth_time rule, the same for the web and the native flow (#445).
     * Without an auth_time claim, the step-up counts only where the provider doesn't have
     * to report one. A reported auth_time must be an integer from the start of this
     * attempt to now, with the skew on both sides; anything else is refused.
     *
     * @param array<string, mixed> $claims the ID token's claims
     */
    public static function stepUpAuthTimeAccepted(string $name, array $claims, int $startedAt, int $now): bool
    {
        if (!array_key_exists('auth_time', $claims)) {
            return !self::requiresStepUpAuthTime($name);
        }
        $authTime = $claims['auth_time'];

        return is_int($authTime)
            && $authTime >= $startedAt - self::STEP_UP_AUTH_TIME_SKEW_SECONDS
            && $authTime <= $now + self::STEP_UP_AUTH_TIME_SKEW_SECONDS;
    }

    /**
     * Whether verified ID-token claims allow this account into ChitChat. Only the
     * central login grants access per service: its nx_services claim must be a list
     * of strings that holds ChitChat's grant. Anything else, missing included, is no.
     *
     * @param array<string, mixed> $claims
     */
    public function grantsAccess(array $claims): bool
    {
        if (!self::passesGrants($this->name)) {
            return true;
        }

        return in_array(self::SERVICE_GRANT, self::grants($claims) ?? [], true);
    }

    /**
     * Whether verified ID-token claims grant upload trust (#496): the same claim, with the
     * same exact-type rules, must list UPLOAD_GRANT. Always false for a provider that passes
     * no grants, so Google and Twitch never touch it.
     *
     * @param array<string, mixed> $claims
     */
    public function grantsUploads(array $claims): bool
    {
        return self::passesGrants($this->name) && in_array(self::UPLOAD_GRANT, self::grants($claims) ?? [], true);
    }

    /** Whether this provider passes per-service grants, and so syncs upload trust (#496). */
    public static function passesGrants(string $name): bool
    {
        return in_array($name, self::GRANTING_PROVIDERS, true);
    }

    /** @return list<string> providers whose accounts get upload trust from the provider (#496) */
    public static function grantingProviders(): array
    {
        return self::GRANTING_PROVIDERS;
    }

    /**
     * The grant names bin/chitchat-revoke understands: losing access, or losing uploads (#496).
     *
     * @return array{access:string, uploads:string}
     */
    public static function grantNames(): array
    {
        return ['access' => self::SERVICE_GRANT, 'uploads' => self::UPLOAD_GRANT];
    }

    /**
     * The claim's grants: a list of strings, or null for anything else (missing included).
     *
     * @param array<string, mixed> $claims
     * @return ?list<string>
     */
    private static function grants(array $claims): ?array
    {
        $services = $claims[self::SERVICE_GRANT_CLAIM] ?? null;
        if (!is_array($services) || !array_is_list($services)) {
            return null;
        }
        foreach ($services as $service) {
            if (!is_string($service)) {
                return null;
            }
        }

        return $services;
    }

    public static function redirectUri(Config $config): string
    {
        return $config->oidcRedirectOrigin . '/api/v1/oidc/callback.php';
    }

    /**
     * The picture address from an ID token, if it points at this provider's
     * own image host; null for anything else, so the server never fetches an
     * address a token could steer elsewhere.
     */
    public function pictureUrl(mixed $claim): ?string
    {
        if (!is_string($claim) || $claim === '') {
            return null;
        }
        if ($this->endpointOverride !== null) {
            // A local mock provider (development and test only) serves its own pictures.
            return str_starts_with($claim, $this->endpointOverride . '/') ? $claim : null;
        }
        $parts = parse_url($claim);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['port'])) {
            return null;
        }
        $host = strtolower($parts['host'] ?? '');
        $allowed = match ($this->name) {
            'google' => str_ends_with($host, '.googleusercontent.com'),
            'twitch' => $host === 'static-cdn.jtvnw.net',
            default => false,
        };
        if (!$allowed) {
            return null;
        }

        // Google serves 96-pixel pictures unless asked for more; ask for enough to crop.
        return $this->name === 'google' ? (preg_replace('/=s\d+(-c)?$/', '=s512-c', $claim) ?? $claim) : $claim;
    }
}
