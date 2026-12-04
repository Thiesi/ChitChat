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

    /**
     * Whether a step-up through this provider must report auth_time. Google (asked
     * with max_age=0) and the central login (#441) always do, and only auth_time
     * shows that they asked again; the native flow has required it all along (#445).
     * Twitch has no such claim.
     */
    public function stepUpRequiresAuthTime(): bool
    {
        return in_array($this->name, ['google', 'networkxxiii'], true);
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
        if ($this->name !== 'networkxxiii') {
            return true;
        }
        $services = $claims[self::SERVICE_GRANT_CLAIM] ?? null;
        if (!is_array($services) || !array_is_list($services)) {
            return false;
        }
        foreach ($services as $service) {
            if (!is_string($service)) {
                return false;
            }
        }

        return in_array(self::SERVICE_GRANT, $services, true);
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
