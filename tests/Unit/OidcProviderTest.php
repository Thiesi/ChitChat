<?php

declare(strict_types=1);

namespace ChitChat\Tests\Unit;

use ChitChat\Auth\Oidc\OidcProvider;
use ChitChat\Config;
use PHPUnit\Framework\TestCase;

final class OidcProviderTest extends TestCase
{
    public function testPicturesComeOnlyFromTheProvidersOwnImageHosts(): void
    {
        $google = $this->provider('google');
        self::assertSame(
            'https://lh3.googleusercontent.com/a/ACg8ocK=s512-c',
            $google->pictureUrl('https://lh3.googleusercontent.com/a/ACg8ocK=s96-c'),
            'Google pictures are fetched at a size worth cropping.',
        );
        self::assertSame(
            'https://static-cdn.jtvnw.net/jtv_user_pictures/abc-profile_image-300x300.png',
            $this->provider('twitch')->pictureUrl('https://static-cdn.jtvnw.net/jtv_user_pictures/abc-profile_image-300x300.png'),
        );

        foreach ([
            'http://lh3.googleusercontent.com/a/x',
            'https://lh3.googleusercontent.com:8443/a/x',
            'https://user@lh3.googleusercontent.com/a/x',
            'https://googleusercontent.com.evil.example/a/x',
            'https://169.254.169.254/latest/meta-data',
            'https://static-cdn.jtvnw.net/a.png',
            'file:///etc/passwd',
            '',
            null,
            42,
        ] as $claim) {
            self::assertNull($google->pictureUrl($claim), var_export($claim, true));
        }
        self::assertNull($this->provider('twitch')->pictureUrl('https://lh3.googleusercontent.com/a/x'));
    }

    public function testAMockProviderMayServeOnlyItsOwnPictures(): void
    {
        $mock = $this->provider('google', 'http://127.0.0.1:9177');
        self::assertSame('http://127.0.0.1:9177/picture.png', $mock->pictureUrl('http://127.0.0.1:9177/picture.png'));
        self::assertNull($mock->pictureUrl('http://127.0.0.1:9178/picture.png'));
        self::assertNull($mock->pictureUrl('https://lh3.googleusercontent.com/a/x'));
    }

    public function testTheCentralLoginUsesItsDiscoveryEndpointsAndExactIssuer(): void
    {
        $provider = OidcProvider::configured($this->config(['networkxxiii' => [
            'client_id' => 'chitchat', 'client_secret' => 'secret', 'endpoint_override' => '',
        ]]))['networkxxiii'];
        self::assertSame('NETWORK XXIII', $provider->label);
        // The trailing slash is part of the issuer, and no other form is accepted.
        self::assertSame(['https://login.networkxxiii.de/'], $provider->issuers);
        self::assertSame('https://login.networkxxiii.de/oauth2/auth', $provider->authorizationEndpoint);
        self::assertSame('https://login.networkxxiii.de/oauth2/token', $provider->tokenEndpoint);
        self::assertSame('https://login.networkxxiii.de/.well-known/jwks.json', $provider->jwksUri);
        self::assertFalse($provider->offersPictures());
        self::assertTrue($provider->stepUpRequiresAuthTime());
        self::assertNull($provider->pictureUrl('https://login.networkxxiii.de/picture.png'));
        self::assertSame('NETWORK XXIII', OidcProvider::labelFor('networkxxiii'));
        self::assertSame('Twitch', OidcProvider::labelFor('twitch'));
        self::assertSame('other', OidcProvider::labelFor('other'));
    }

    public function testOnlyTheCentralLoginChecksAServiceGrant(): void
    {
        $central = $this->provider('networkxxiii');
        self::assertTrue($central->grantsAccess(['nx_services' => ['chitchat']]));
        self::assertTrue($central->grantsAccess(['nx_services' => ['newsstand', 'chitchat', 'edict']]));
        foreach ([[], ['nx_services' => null], ['nx_services' => []], ['nx_services' => 'chitchat'],
            ['nx_services' => ['newsstand']], ['nx_services' => ['chitchat', 1]], ['nx_services' => ['chitchat' => 'chitchat']],
            ['nx_services' => [['chitchat']]], ['nx_services' => ['CHITCHAT']], ['nx_services' => [' chitchat']]] as $claims) {
            self::assertFalse($central->grantsAccess($claims), json_encode($claims, JSON_THROW_ON_ERROR));
        }
        foreach (['google', 'twitch'] as $name) {
            self::assertTrue($this->provider($name)->grantsAccess([]), $name);
            self::assertTrue($this->provider($name)->offersPictures(), $name);
            self::assertFalse($this->provider($name)->stepUpRequiresAuthTime(), $name);
        }
    }

    public function testOneStepUpAuthTimeRuleForTheWebAndTheNativeFlow(): void
    {
        $started = 1_000_000;
        $now = $started + 20;
        foreach (['google' => true, 'twitch' => true, 'networkxxiii' => false] as $name => $withoutOne) {
            self::assertSame($withoutOne, OidcProvider::stepUpAuthTimeAccepted($name, [], $started, $now), "{$name} without auth_time");
            foreach ([$started - 60, $started, $now, $now + 60] as $fits) {
                self::assertTrue(OidcProvider::stepUpAuthTimeAccepted($name, ['auth_time' => $fits], $started, $now), "{$name} {$fits}");
            }
            foreach ([$started - 61, $now + 61, (string) $now, (float) $now, null, true] as $refused) {
                self::assertFalse(OidcProvider::stepUpAuthTimeAccepted($name, ['auth_time' => $refused], $started, $now),
                    $name . ' ' . var_export($refused, true));
            }
        }
    }

    /** @param array<string, array{client_id:string, client_secret:string, endpoint_override:string}> $providers */
    private function config(array $providers): Config
    {
        $base = Config::fromEnvironment();
        $arguments = [];
        foreach ((new \ReflectionClass(Config::class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $name = $parameter->getName();
            $arguments[$name] = match ($name) {
                'oidcProviders' => $providers,
                'oidcRedirectOrigin' => 'https://chat.test',
                default => $base->{$name},
            };
        }

        return new Config(...$arguments);
    }

    private function provider(string $name, ?string $override = null): OidcProvider
    {
        return new OidcProvider(
            name: $name,
            label: ucfirst($name),
            clientId: 'client',
            clientSecret: 'secret',
            issuers: ['https://issuer.test'],
            authorizationEndpoint: 'https://issuer.test/authorize',
            tokenEndpoint: 'https://issuer.test/token',
            jwksUri: 'https://issuer.test/keys',
            endpointOverride: $override,
        );
    }
}
