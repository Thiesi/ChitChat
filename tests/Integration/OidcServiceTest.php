<?php

declare(strict_types=1);

namespace ChitChat\Tests\Integration;

use ChitChat\Account\AccountClosureService;
use ChitChat\Account\AvatarService;
use ChitChat\Admin\LockdownService;
use ChitChat\Auth\AuthenticatedUser;
use ChitChat\Auth\AuthService;
use ChitChat\Auth\Oidc\OidcHttpClient;
use ChitChat\Auth\Oidc\OidcRedirectException;
use ChitChat\Auth\Oidc\OidcService;
use ChitChat\Auth\SessionManager;
use ChitChat\Auth\UserRepository;
use ChitChat\Http\ApiException;

final class OidcServiceTest extends DatabaseTestCase
{
    private FakeProvider $provider;
    private OidcService $oidc;

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
        $this->provider = new FakeProvider();
        $config = $this->configWith([
            'oidcProviders' => ['google' => [
                'client_id' => FakeProvider::CLIENT_ID,
                'client_secret' => FakeProvider::CLIENT_SECRET,
                'endpoint_override' => FakeProvider::ISSUER,
            ]],
            'oidcRedirectOrigin' => 'https://chat.test',
        ]);
        $this->oidc = new OidcService($this->pdo, $config, $this->provider);
    }

    public function testConnectingAProviderUsesPkceStateAndNonceAndStoresOnlyTheSubject(): void
    {
        [, $member] = $this->users();
        $this->signInAs($member);

        $query = $this->authorize('link', $member);
        self::assertSame('openid', $query['scope']);
        self::assertSame('https://chat.test/api/v1/oidc/callback.php', $query['redirect_uri']);
        self::assertSame('S256', $query['code_challenge_method']);

        $this->provider->subject = 'google-member';
        self::assertSame('/account.php?connected=google', $this->oidc->complete(['state' => $query['state'], 'code' => 'code-1'], '127.0.0.2'));
        self::assertSame(['google'], array_column($this->oidc->identities($member->id), 'provider'));
        $stored = $this->pdo->query('SELECT provider, subject FROM user_identities')?->fetchAll();
        self::assertSame([['provider' => 'google', 'subject' => 'google-member']], $stored);

        // A state works once.
        try {
            $this->oidc->complete(['state' => $query['state'], 'code' => 'code-1'], '127.0.0.2');
            self::fail('Expected a used state to be refused.');
        } catch (ApiException $exception) {
            self::assertSame('oidc_flow_expired', $exception->errorCode);
        }
        self::assertSame(1, $this->provider->keyFetches, 'Signing keys are cached.');
    }

    public function testSignInRefusesUnconnectedAccountsLockdownAndForeignTokens(): void
    {
        [$root, $member] = $this->users();
        $this->signInAs($member);
        $this->provider->subject = 'google-member';
        $this->oidc->complete(['state' => $this->authorize('link', $member)['state'], 'code' => 'c'], '127.0.0.2');
        $_SESSION = [];

        // With registration closed, an unknown provider account cannot sign up.
        $this->pdo->exec('UPDATE system_settings SET registration_enabled = FALSE WHERE id = 1');
        $this->provider->subject = 'google-stranger';
        $this->assertRedirectMessage('login', 'new accounts are not being accepted right now');
        $this->pdo->exec('UPDATE system_settings SET registration_enabled = TRUE WHERE id = 1');

        (new LockdownService($this->pdo))->update($root, true, 'Back soon.', false, '127.0.0.1');
        $this->provider->subject = 'google-member';
        $this->assertRedirectMessage('login', 'Back soon.');
        (new LockdownService($this->pdo))->update($root, false, null, false, '127.0.0.1');

        $this->provider->nonceOverride = 'from-another-attempt';
        $this->assertRedirectMessage('login', 'does not belong to this sign-in attempt');
        $this->provider->nonceOverride = null;

        $this->assertRedirectMessage('login', 'was cancelled', ['error' => 'access_denied']);
    }

    public function testAProviderAccountConnectsToOneChitChatAccountOnly(): void
    {
        [$root, $member] = $this->users();
        $this->provider->subject = 'google-shared';
        $this->signInAs($member);
        $this->oidc->complete(['state' => $this->authorize('link', $member)['state'], 'code' => 'c'], '127.0.0.2');

        $this->signInAs($root);
        try {
            $this->oidc->complete(['state' => $this->authorize('link', $root)['state'], 'code' => 'c'], '127.0.0.1');
            self::fail('Expected the second connection to be refused.');
        } catch (OidcRedirectException $exception) {
            self::assertStringContainsString('already connected to another account', $exception->getMessage());
        }

        $this->oidc->unlink($member, 'google', '127.0.0.2');
        self::assertSame([], $this->oidc->identities($member->id));
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'account.identity_unlinked'")?->fetchColumn());
    }

    public function testSigningUpThroughAProviderCreatesAnAccountWithoutAPassword(): void
    {
        $this->users();
        $this->provider->subject = 'google-newcomer';
        $state = $this->authorize('login', null)['state'];
        self::assertSame('/?sign_up=continue', $this->oidc->complete(['state' => $state, 'code' => 'c'], '127.0.0.3'));
        self::assertSame(['id' => 'google', 'label' => 'Google'], $this->oidc->pendingSignUp());

        $user = $this->oidc->completeSignUp('Newcomer', null, '127.0.0.3');
        self::assertNull($this->oidc->pendingSignUp(), 'A pending sign-up is used once.');
        $users = new UserRepository($this->pdo);
        self::assertFalse($users->hasPassword($user->id));
        self::assertSame(['google'], array_column($this->oidc->identities($user->id), 'provider'));
        self::assertSame(
            'google',
            $this->pdo->query("SELECT metadata_json->>'provider' FROM audit_log WHERE action = 'auth.register' AND subject_id = '{$user->id}'")?->fetchColumn(),
        );

        // The random password hash can never be used to sign in.
        try {
            (new AuthService($this->pdo, $this->config))->login('Newcomer', 'any password at all', '127.0.0.3');
            self::fail('A password-less account must not accept a password.');
        } catch (ApiException $exception) {
            self::assertSame('invalid_credentials', $exception->errorCode);
        }

        // The only way in cannot be disconnected until a password exists.
        try {
            $this->oidc->unlink($user, 'google', '127.0.0.3');
            self::fail('Expected the last sign-in method to be kept.');
        } catch (ApiException $exception) {
            self::assertSame('last_sign_in_method', $exception->errorCode);
        }
        (new AuthService($this->pdo, $this->config))->changePassword($user, '', 'a freshly chosen password', '127.0.0.3');
        self::assertTrue($users->hasPassword($user->id));
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'auth.password_set'")?->fetchColumn());
        $user = $users->findAuthenticatedById($user->id);
        self::assertNotNull($user);
        $this->oidc->unlink($user, 'google', '127.0.0.3');

        // A sign-up that was never finished expires; so does a cancelled one.
        $_SESSION['oidc_sign_up'] = ['provider' => 'google', 'subject' => 'late', 'created_at' => time() - 3600];
        self::assertNull($this->oidc->pendingSignUp());
        $_SESSION['oidc_sign_up'] = ['provider' => 'google', 'subject' => 'later', 'created_at' => time()];
        $this->oidc->cancelSignUp();
        $this->expectExceptionObject(new ApiException(400, 'oidc_sign_up_expired', 'This sign-up has expired. Please continue with your sign-in provider again.'));
        $this->oidc->completeSignUp('Latecomer', null, '127.0.0.3');
    }

    public function testProviderSignUpPreservesItsVerifiedIdentityUntilTheCurrentRulesAreAccepted(): void
    {
        [$root] = $this->users();
        $this->provider->subject = 'policy-newcomer';
        $state = $this->authorize('login', null)['state'];
        self::assertSame('/?sign_up=continue', $this->oidc->complete(['state' => $state, 'code' => 'c'], '127.0.0.3'));
        $policies = new \ChitChat\Policy\PolicyService($this->pdo, $this->config);
        $policies->update($root, 'rules', 'hosted', 'Rules', null, true, null, '127.0.0.1');
        try {
            $this->oidc->completeSignUp('PolicyNewcomer', null, '127.0.0.3');
            self::fail('A verified provider identity alone does not accept the rules.');
        } catch (ApiException $exception) {
            self::assertSame('rules_acceptance_required', $exception->errorCode);
        }
        self::assertNotNull($this->oidc->pendingSignUp());
        $user = $this->oidc->completeSignUp('PolicyNewcomer', null, '127.0.0.3', 1);
        self::assertSame(1, $user->toSessionArray()['rules']['accepted_version']);
        self::assertNull($this->oidc->pendingSignUp());
    }

    public function testStepUpNeedsAFreshSignInWithTheConnectedProviderAccount(): void
    {
        [, $member] = $this->users();
        $this->provider->subject = 'google-member';
        $this->signInAs($member);
        $this->oidc->complete(['state' => $this->authorize('link', $member)['state'], 'code' => 'c'], '127.0.0.2');

        $query = $this->authorize('step_up', $member);
        self::assertSame('0', $query['max_age'], 'Google gets the standard max_age=0.');
        // Like real Google, no auth_time: what this proves is a current Google session for
        // the connected account (#445).
        $this->provider->authTime = null;
        self::assertSame('/step-up-complete.php?confirmed=1', $this->oidc->complete(['state' => $query['state'], 'code' => 'c'], '127.0.0.2'));
        $status = SessionManager::privilegedStepUpStatus($member, $this->config);
        self::assertTrue($status['active']);
        self::assertSame('google', $status['method']);
        unset($_SESSION['privileged_step_up']);

        // A reported auth_time must be an integer from this attempt (#445), as in the native flow.
        $this->provider->authTime = time() - 3600;
        $this->assertStepUpRefused($member, 'did not ask you to sign in again');
        $this->provider->authTime = time() + 3600;
        $this->assertStepUpRefused($member, 'did not ask you to sign in again');
        $this->provider->authTime = null;
        $this->provider->extraClaims = ['auth_time' => (string) time()];
        $this->assertStepUpRefused($member, 'did not ask you to sign in again');
        $this->provider->extraClaims = null;
        $this->provider->authTime = time() + 30;
        $query = $this->authorize('step_up', $member);
        self::assertSame('/step-up-complete.php?confirmed=1', $this->oidc->complete(['state' => $query['state'], 'code' => 'c'], '127.0.0.2'));
        unset($_SESSION['privileged_step_up']);
        // Nor does somebody else's provider account.
        $this->provider->authTime = null;
        $this->provider->subject = 'google-someone-else';
        $this->assertStepUpRefused($member, 'is not the one connected to your account');
        self::assertFalse(SessionManager::privilegedStepUpStatus($member, $this->config)['active']);
        self::assertSame(4, (int) $this->pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'auth.privileged_step_up_failed'")?->fetchColumn());
    }

    public function testRestoringThroughAProviderNeedsAClosingAccount(): void
    {
        [, $member] = $this->users();
        $this->provider->subject = 'google-member';
        $this->signInAs($member);
        $this->oidc->complete(['state' => $this->authorize('link', $member)['state'], 'code' => 'c'], '127.0.0.2');
        $_SESSION = [];

        $this->assertRedirectMessage('restore', 'not awaiting closure');
        $this->provider->subject = 'google-stranger';
        $this->assertRedirectMessage('restore', 'No account here is connected to this Google account');

        (new AccountClosureService($this->pdo, $this->config))->request($member, '127.0.0.2');
        // A closing account cannot simply sign in; it has to be restored.
        $this->provider->subject = 'google-member';
        $this->assertRedirectMessage('login', 'Restore a closing account');
    }

    public function testAPictureIsFetchedOnlyOnRequestAndOnlyFromTheProvider(): void
    {
        [, $member] = $this->users();
        $this->provider->subject = 'google-member';
        $this->signInAs($member);
        $this->oidc->complete(['state' => $this->authorize('link', $member)['state'], 'code' => 'c'], '127.0.0.2');

        $query = $this->authorize('picture', $member);
        self::assertSame('openid profile', $query['scope'], 'Only the picture round trip asks for the profile.');
        $this->provider->pictureClaim = FakeProvider::ISSUER . '/picture.png';
        // A 1 x 1 PNG.
        $this->provider->picture = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/iZk9HQAAAABJRU5ErkJggg==', true);
        self::assertSame('/account.php?picture=ready', $this->oidc->complete(['state' => $query['state'], 'code' => 'c'], '127.0.0.2'));
        $avatars = new AvatarService($this->pdo, $this->config);
        $import = $avatars->peekImport($member->id);
        self::assertSame('image/png', $import['media_type'] ?? null);
        self::assertSame($this->provider->picture, $import['image'] ?? null);
        // Showing it for the crop leaves it waiting; saving it uses it up (#496).
        self::assertSame($import, $avatars->peekImport($member->id));
        $png = $this->provider->picture;

        // An address outside the provider, or something that is no image, is refused.
        $this->provider->pictureClaim = 'https://evil.example/picture.png';
        $this->assertPictureRefused($member, 'has no profile picture to use');
        $this->provider->pictureClaim = FakeProvider::ISSUER . '/picture.png';
        $this->provider->picture = '<svg xmlns="http://www.w3.org/2000/svg"/>';
        $this->assertPictureRefused($member, 'is not a JPEG, PNG, or WebP image');
        self::assertSame($png, $avatars->peekImport($member->id)['image'] ?? null, 'A refused picture never replaces the waiting one.');
    }

    private function assertPictureRefused(AuthenticatedUser $user, string $message): void
    {
        $state = $this->authorize('picture', $user)['state'];
        try {
            $this->oidc->complete(['state' => $state, 'code' => 'c'], '127.0.0.2');
            self::fail("Expected: {$message}");
        } catch (OidcRedirectException $exception) {
            self::assertSame('/account.php?picture=failed', $exception->returnTo);
            self::assertStringContainsString($message, $exception->getMessage());
        }
    }

    private function assertStepUpRefused(AuthenticatedUser $user, string $message, ?OidcService $oidc = null, string $provider = 'google'): void
    {
        $oidc ??= $this->oidc;
        $state = $this->authorize('step_up', $user, $oidc, $provider)['state'];
        try {
            $oidc->complete(['state' => $state, 'code' => 'c'], '127.0.0.2');
            self::fail("Expected: {$message}");
        } catch (OidcRedirectException $exception) {
            self::assertSame('/step-up-complete.php', $exception->returnTo);
            self::assertStringContainsString($message, $exception->getMessage());
        }
    }

    /**
     * Starts a flow and returns the authorization request's query; the fake
     * provider remembers the nonce and PKCE challenge, as a real one would.
     *
     * @return array<string, string>
     */
    private function authorize(string $purpose, ?AuthenticatedUser $user, ?OidcService $oidc = null, string $provider = 'google'): array
    {
        parse_str((string) parse_url(($oidc ?? $this->oidc)->begin($provider, $purpose, $user), PHP_URL_QUERY), $query);
        $this->provider->nonce = (string) $query['nonce'];
        $this->provider->challenge = (string) $query['code_challenge'];

        /** @var array<string, string> $query */
        return $query;
    }

    /** @param array<string, string> $extra */
    private function assertRedirectMessage(string $purpose, string $message, array $extra = []): void
    {
        $state = $this->authorize($purpose, null)['state'];
        try {
            $this->oidc->complete(['state' => $state, 'code' => 'c', ...$extra], '127.0.0.9');
            self::fail("Expected: {$message}");
        } catch (OidcRedirectException $exception) {
            self::assertStringContainsString($message, $exception->getMessage());
        }
    }

    /** The central login (#441): an OidcService that offers only NETWORK XXIII, at the fake provider. */
    private function networkXxiii(): OidcService
    {
        $config = $this->configWith([
            'oidcProviders' => ['networkxxiii' => [
                'client_id' => FakeProvider::CLIENT_ID,
                'client_secret' => FakeProvider::CLIENT_SECRET,
                'endpoint_override' => FakeProvider::ISSUER,
            ]],
            'oidcRedirectOrigin' => 'https://chat.test',
        ]);

        return new OidcService($this->pdo, $config, $this->provider);
    }

    public function testTheCentralLoginLetsInOnlyAccountsWithTheChitChatGrant(): void
    {
        $oidc = $this->networkXxiii();
        [, $member] = $this->users();
        $this->provider->subject = 'nx-member';
        $this->signInAs($member);
        // The list holds all of the account's grants; ChitChat's is one of them.
        $this->provider->extraClaims = ['nx_services' => ['newsstand', 'chitchat', 'edict']];
        $query = $this->authorize('link', $member, $oidc, 'networkxxiii');
        self::assertSame('openid', $query['scope'], 'Only openid: nx_services comes with every ID token.');
        self::assertSame('/account.php?connected=networkxxiii', $oidc->complete(['state' => $query['state'], 'code' => 'c'], '127.0.0.2'));
        self::assertSame('NETWORK XXIII', $oidc->identities($member->id)[0]['label']);

        $refusals = [
            'no claim' => [],
            'other services only' => ['nx_services' => ['newsstand', 'edict']],
            'a string' => ['nx_services' => 'chitchat'],
            'a space-separated string' => ['nx_services' => 'newsstand chitchat'],
            'a non-string entry' => ['nx_services' => ['chitchat', 5]],
            'an object' => ['nx_services' => ['chitchat' => true]],
            'null' => ['nx_services' => null],
            'a near miss' => ['nx_services' => ['ChitChat', 'chitchat ']],
        ];
        $expected = 0;
        foreach ($refusals as $case => $claims) {
            $this->provider->extraClaims = $claims;
            foreach (['link', 'step_up'] as $purpose) {
                $this->provider->authTime = time();
                $state = $this->authorize($purpose, $member, $oidc, 'networkxxiii')['state'];
                $this->assertNoAccess($oidc, $state, $case, $purpose === 'link' ? '/account.php' : '/step-up-complete.php');
                $expected++;
            }
        }
        $_SESSION = [];
        $this->provider->extraClaims = ['nx_services' => ['newsstand']];
        foreach (['login', 'restore'] as $purpose) {
            $state = $this->authorize($purpose, null, $oidc, 'networkxxiii')['state'];
            $this->assertNoAccess($oidc, $state, $purpose, $purpose === 'login' ? '/' : '/restore-account.php');
            $expected++;
        }
        self::assertArrayNotHasKey('auth', $_SESSION, 'A refused sign-in signs nobody in.');
        self::assertArrayNotHasKey('oidc_sign_up', $_SESSION, 'Nor offers a sign-up.');

        $audits = $this->pdo->query("SELECT actor_user_id, metadata_json::text AS metadata FROM audit_log WHERE action = 'auth.oidc_service_denied' ORDER BY id")?->fetchAll();
        self::assertIsArray($audits);
        self::assertCount($expected, $audits);
        self::assertSame($member->id, (int) $audits[0]['actor_user_id']);
        self::assertNull($audits[$expected - 1]['actor_user_id'], 'A refused sign-in has no actor.');
        foreach ($audits as $audit) {
            $metadata = json_decode((string) $audit['metadata'], true, 8, JSON_THROW_ON_ERROR);
            self::assertIsArray($metadata);
            ksort($metadata);
            // jsonb keeps no key order, so compare sorted.
            self::assertSame(['provider', 'purpose'], array_keys($metadata), 'No subject and no claims in the audit.');
            self::assertSame('networkxxiii', $metadata['provider']);
        }

        // With the grant, the connected account signs in. Signing in rotates the
        // session identifier, which needs an active PHP session on the CLI too.
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_id(bin2hex(random_bytes(16)));
            session_start();
        }
        $_SESSION = [];
        try {
            $this->provider->extraClaims = ['nx_services' => ['chitchat']];
            $state = $this->authorize('login', null, $oidc, 'networkxxiii')['state'];
            self::assertSame('/', $oidc->complete(['state' => $state, 'code' => 'c'], '127.0.0.2'));
            self::assertSame($member->id, $_SESSION['auth']['user_id']);
        } finally {
            session_write_close();
        }
    }

    /**
     * #496: a sign-up through the central login takes the upload grant from its own token, set
     * in the account's creation transaction, so a granted newcomer can upload in the first session.
     */
    public function testACentralLoginSignUpGetsProviderTrustFromItsOwnTokenAtCreation(): void
    {
        $oidc = $this->networkXxiii();
        $this->users();
        $this->pdo->exec('UPDATE system_settings SET uploads_need_trust = TRUE');
        $trust = new \ChitChat\Upload\UploadTrustService($this->pdo);
        $users = new UserRepository($this->pdo);

        foreach ([
            'Granted' => [['chitchat', 'chitchat-uploads'], true],
            'Ungranted' => [['chitchat', 'ChitChat-uploads'], false],
        ] as $username => [$services, $granted]) {
            $this->provider->subject = 'nx-' . strtolower($username);
            $this->provider->extraClaims = ['nx_services' => $services];
            $state = $this->authorize('login', null, $oidc, 'networkxxiii')['state'];
            self::assertSame('/?sign_up=continue', $oidc->complete(['state' => $state, 'code' => 'c'], '127.0.0.3'));
            $user = $users->findAuthenticatedById($oidc->completeSignUp($username, null, '127.0.0.3')->id) ?? self::fail('No account.');
            // Created while uploads need trust: no steward trust; the provider decides.
            self::assertSame(['steward' => false, 'provider' => $granted], $trust->state($user->id), $username);
            self::assertSame($granted, $trust->allowedFor($user), $username);
        }
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'auth.provider_upload_grant_synced' AND metadata_json->>'source' = 'sign_up'")?->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM realtime_events WHERE event_type = 'uploads_allowed_changed'")?->fetchColumn(),
            'A new account has no session to tell.');

        // Google passes no grants: its sign-ups never get provider trust.
        $this->provider->subject = 'google-signup';
        $this->provider->extraClaims = ['nx_services' => ['chitchat', 'chitchat-uploads']];
        $state = $this->authorize('login', null)['state'];
        self::assertSame('/?sign_up=continue', $this->oidc->complete(['state' => $state, 'code' => 'c'], '127.0.0.3'));
        $googler = $this->oidc->completeSignUp('Googler', null, '127.0.0.3');
        self::assertSame(['steward' => false, 'provider' => false], $trust->state($googler->id));
    }

    /** #496: every round trip with the central login syncs its upload grant, from that token's claims. */
    public function testTheCentralLoginsUploadGrantIsSyncedAtEveryRoundTrip(): void
    {
        $oidc = $this->networkXxiii();
        [, $member] = $this->users();
        $trust = new \ChitChat\Upload\UploadTrustService($this->pdo);
        $this->provider->subject = 'nx-member';
        $this->signInAs($member);
        $this->provider->extraClaims = ['nx_services' => ['chitchat', 'chitchat-uploads']];
        $oidc->complete(['state' => $this->authorize('link', $member, $oidc, 'networkxxiii')['state'], 'code' => 'c'], '127.0.0.2');
        self::assertSame(['steward' => null, 'provider' => true], $trust->state($member->id));
        // Step-up with the central login needs a fresh auth_time (#445).
        $this->provider->authTime = time();

        // The same exact-string rules as the access grant: near misses don't count.
        foreach ([['chitchat', 'ChitChat-uploads'], ['chitchat', 'chitchat-uploads ']] as $services) {
            $this->provider->extraClaims = ['nx_services' => $services];
            $oidc->complete(['state' => $this->authorize('step_up', $member, $oidc, 'networkxxiii')['state'], 'code' => 'c'], '127.0.0.2');
            self::assertFalse($trust->state($member->id)['provider'], json_encode($services, JSON_THROW_ON_ERROR));
        }
        $this->provider->extraClaims = ['nx_services' => ['chitchat-uploads', 'chitchat']];
        $oidc->complete(['state' => $this->authorize('step_up', $member, $oidc, 'networkxxiii')['state'], 'code' => 'c'], '127.0.0.2');
        self::assertTrue($trust->state($member->id)['provider']);

        // Without access the round trip is refused, but its fresh answer still clears the upload
        // trust, even when the token lists the upload grant: no access, no uploads. Only ever clears.
        $this->provider->extraClaims = ['nx_services' => ['chitchat-uploads']];
        try {
            $oidc->complete(['state' => $this->authorize('step_up', $member, $oidc, 'networkxxiii')['state'], 'code' => 'c'], '127.0.0.2');
            self::fail('The round trip needs the access grant.');
        } catch (OidcRedirectException) {
            self::assertFalse($trust->state($member->id)['provider']);
        }
        $this->provider->extraClaims = ['nx_services' => ['chitchat', 'chitchat-uploads']];
        $oidc->complete(['state' => $this->authorize('step_up', $member, $oidc, 'networkxxiii')['state'], 'code' => 'c'], '127.0.0.2');
        self::assertTrue($trust->state($member->id)['provider']);

        // Disconnecting the central login takes its trust along, in the same transaction.
        $oidc->unlink($member, 'networkxxiii', '127.0.0.2');
        self::assertSame(['steward' => null, 'provider' => false], $trust->state($member->id));
        self::assertNull($this->pdo->query("SELECT upload_trust_provider_at FROM users WHERE id = {$member->id}")?->fetchColumn());
        self::assertFalse($this->pdo->inTransaction());
    }

    public function testTheCentralLoginsNativeProofIsRefusedWithoutTheGrantToo(): void
    {
        $oidc = $this->networkXxiii();
        $this->provider->extraClaims = ['nx_services' => ['newsstand']];
        parse_str((string) parse_url($oidc->begin('networkxxiii', 'login', null,
            \ChitChat\Auth\NativeAuth\NativeAuthConfiguration::token()), PHP_URL_QUERY), $query);
        $this->provider->nonce = (string) $query['nonce'];
        $this->provider->challenge = (string) $query['code_challenge'];
        try {
            $oidc->verifyCallback(['state' => $query['state'], 'code' => 'c'], '192.0.2.1');
            self::fail('A native proof without the grant must be refused.');
        } catch (OidcRedirectException $exception) {
            self::assertSame('/native-auth.php', $exception->returnTo);
            self::assertSame("Your NETWORK XXIII account doesn't have access to ChitChat.", $exception->getMessage());
        }
    }

    public function testAStepUpThroughTheCentralLoginMustShowItAskedAgain(): void
    {
        $oidc = $this->networkXxiii();
        [, $member] = $this->users();
        $this->provider->subject = 'nx-member';
        $this->provider->extraClaims = ['nx_services' => ['chitchat']];
        $this->signInAs($member);
        $oidc->complete(['state' => $this->authorize('link', $member, $oidc, 'networkxxiii')['state'], 'code' => 'c'], '127.0.0.2');

        $query = $this->authorize('step_up', $member, $oidc, 'networkxxiii');
        self::assertSame('login', $query['prompt']);
        self::assertSame('0', $query['max_age']);
        self::assertArrayNotHasKey('force_verify', $query);
        // Without auth_time nothing shows that the password was asked for again.
        $this->provider->authTime = null;
        $this->assertStepUpRefused($member, 'did not ask you to sign in again', $oidc, 'networkxxiii');
        $this->provider->authTime = time() - 3600;
        $this->assertStepUpRefused($member, 'did not ask you to sign in again', $oidc, 'networkxxiii');

        $this->provider->authTime = time();
        $query = $this->authorize('step_up', $member, $oidc, 'networkxxiii');
        self::assertSame('/step-up-complete.php?confirmed=1', $oidc->complete(['state' => $query['state'], 'code' => 'c'], '127.0.0.2'));
        self::assertSame('networkxxiii', SessionManager::privilegedStepUpStatus($member, $this->config)['method']);
    }

    public function testTheCentralLoginHasNoPictureToFetch(): void
    {
        $oidc = $this->networkXxiii();
        [, $member] = $this->users();
        $this->signInAs($member);
        try {
            $oidc->begin('networkxxiii', 'picture', $member);
            self::fail('The central login has no picture round trip.');
        } catch (ApiException $exception) {
            self::assertSame('validation_error', $exception->errorCode);
        }
        self::assertArrayNotHasKey('oidc_flows', $_SESSION);
    }

    private function assertNoAccess(OidcService $oidc, string $state, string $case, string $returnTo): void
    {
        try {
            $oidc->complete(['state' => $state, 'code' => 'c'], '127.0.0.2');
            self::fail("Expected no access: {$case}");
        } catch (OidcRedirectException $exception) {
            self::assertSame("Your NETWORK XXIII account doesn't have access to ChitChat.", $exception->getMessage(), $case);
            self::assertSame($returnTo, $exception->returnTo, $case);
        }
    }

    public function testNativeVerificationStagesNoWebEffectsAndCannotFallThroughToWebCompletion(): void
    {
        [$root, $member] = $this->users();
        $this->signInAs($root);
        $browserAuth = $_SESSION['auth'];
        $auditBefore = (int) $this->pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
        $attemptsBefore = (int) $this->pdo->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn();
        foreach (['login', 'restore', 'link', 'step_up', 'picture'] as $purpose) {
            $transaction = \ChitChat\Auth\NativeAuth\NativeAuthConfiguration::token();
            $user = in_array($purpose, ['link', 'step_up', 'picture'], true) ? $member : null;
            parse_str((string) parse_url($this->oidc->begin('google', $purpose, $user, $transaction), PHP_URL_QUERY), $query);
            $this->provider->nonce = (string) $query['nonce'];
            $this->provider->challenge = (string) $query['code_challenge'];
            self::assertStringStartsWith('native.', $query['state']);
            $verified = $this->oidc->verifyCallback(['state' => $query['state'], 'code' => 'verified-code'], '192.0.2.1');
            self::assertSame($transaction, $verified->nativeTransaction);
            self::assertSame($purpose, $verified->purpose);
            self::assertSame($this->provider->subject, $verified->claims['sub']);
            self::assertSame($browserAuth, $_SESSION['auth']);
            self::assertArrayNotHasKey('oidc_sign_up', $_SESSION);
        }
        parse_str((string) parse_url($this->oidc->begin('google', 'link', $member,
            \ChitChat\Auth\NativeAuth\NativeAuthConfiguration::token()), PHP_URL_QUERY), $query);
        $this->provider->nonce = (string) $query['nonce'];
        $this->provider->challenge = (string) $query['code_challenge'];
        try {
            $this->oidc->complete(['state' => $query['state'], 'code' => 'code'], '192.0.2.1');
            self::fail('A native proof must not invoke web completion.');
        } catch (ApiException $exception) {
            self::assertSame('native_flow_required', $exception->errorCode);
        }
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM user_identities')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM avatar_imports')->fetchColumn());
        self::assertSame($auditBefore, (int) $this->pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
        self::assertSame($attemptsBefore, (int) $this->pdo->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn());
        self::assertSame($browserAuth, $_SESSION['auth']);
    }

    public static function optionalPurposes(): iterable
    {
        foreach (['link', 'step_up', 'picture'] as $purpose) yield $purpose => [$purpose];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('optionalPurposes')]
    public function testRevokedHolderFinishesAnOptionalWebFlowWithItsNormalRedirect(string $purpose): void
    {
        [, $member] = $this->users();
        $this->signInAs($member);
        $query = $this->authorize($purpose, $member);
        $binding = SessionManager::loginBinding();
        self::assertNotNull($binding);
        (new \ChitChat\Auth\LoginSessionRepository($this->pdo))->logout($member->id, $binding['id'], $binding['hash']);
        try {
            $this->oidc->complete(['state' => $query['state'], 'code' => 'c'], '127.0.0.2');
            self::fail('The revoked web holder continued a sensitive action.');
        } catch (OidcRedirectException $exception) {
            self::assertStringContainsString('session changed', $exception->getMessage());
        }
        self::assertArrayNotHasKey('auth', $_SESSION);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM user_identities')->fetchColumn());
    }

    private function signInAs(AuthenticatedUser $user): void
    {
        $issued = (new \ChitChat\Auth\LoginSessionRepository($this->pdo))->issue($user);
        $_SESSION['auth'] = ['user_id' => $user->id, 'session_version' => $user->sessionVersion,
            'authenticated_at' => time(), 'login_session_id' => $issued->id, 'push_token' => $issued->token];
    }

    /** @return array{AuthenticatedUser, AuthenticatedUser} */
    private function users(): array
    {
        $auth = new AuthService($this->pdo, $this->config);
        return [
            $auth->register('Root', 'a very secure password', '127.0.0.1'),
            $auth->register('Member', 'another secure password', '127.0.0.2'),
        ];
    }
}

/** Issues real RS256 ID tokens and checks the PKCE verifier, like a provider. */
final class FakeProvider implements OidcHttpClient
{
    public const ISSUER = 'https://idp.test';
    public const CLIENT_ID = 'chitchat-client';
    public const CLIENT_SECRET = 'client-secret';

    public string $subject = 'subject';
    public string $nonce = '';
    public string $challenge = '';
    public ?string $nonceOverride = null;
    public ?int $authTime = null;
    public ?string $pictureClaim = null;
    /** @var ?array<string, mixed> claims added to the next ID tokens, such as nx_services */
    public ?array $extraClaims = null;
    public int $keyFetches = 0;
    private \OpenSSLAsymmetricKey $key;

    public function __construct()
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if (!$key instanceof \OpenSSLAsymmetricKey) {
            throw new \RuntimeException('Unable to generate a test key.');
        }
        $this->key = $key;
    }

    public function postForm(string $url, array $fields): array
    {
        $verifierHash = rtrim(strtr(base64_encode(hash('sha256', $fields['code_verifier'] ?? '', true)), '+/', '-_'), '=');
        if ($url !== self::ISSUER . '/token' || $fields['client_secret'] !== self::CLIENT_SECRET || $verifierHash !== $this->challenge) {
            throw new ApiException(502, 'sign_in_provider_failed', 'The fake provider refused the token request.');
        }
        $now = time();

        $claims = [
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'sub' => $this->subject,
            'nonce' => $this->nonceOverride ?? $this->nonce,
            'iat' => $now,
            'exp' => $now + 300,
        ];
        if ($this->authTime !== null) {
            $claims['auth_time'] = $this->authTime;
        }
        if ($this->extraClaims !== null) {
            $claims = [...$claims, ...$this->extraClaims];
        }
        if ($this->pictureClaim !== null) {
            $claims['picture'] = $this->pictureClaim;
            $claims['name'] = 'Ignored Full Name';
        }

        return ['id_token' => $this->sign($claims)];
    }

    public string $picture = '';

    public function getBytes(string $url, int $maxBytes): string
    {
        return $this->picture;
    }

    public function getJson(string $url): array
    {
        $this->keyFetches++;
        $details = openssl_pkey_get_details($this->key);
        if (!is_array($details)) {
            throw new \RuntimeException('Unable to read the test key.');
        }

        return ['keys' => [[
            'kty' => 'RSA',
            'kid' => 'fake-1',
            'n' => self::b64($details['rsa']['n']),
            'e' => self::b64($details['rsa']['e']),
        ]]];
    }

    /** @param array<string, mixed> $claims */
    private function sign(array $claims): string
    {
        $header = self::b64((string) json_encode(['alg' => 'RS256', 'kid' => 'fake-1']));
        $payload = self::b64((string) json_encode($claims));
        openssl_sign("{$header}.{$payload}", $signature, $this->key, OPENSSL_ALGO_SHA256);

        return "{$header}.{$payload}." . self::b64($signature);
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
