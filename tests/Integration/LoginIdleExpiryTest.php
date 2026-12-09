<?php

declare(strict_types=1);

namespace ChitChat\Tests\Integration;

use ChitChat\Auth\AuthService;
use ChitChat\Auth\AuthenticatedUser;
use ChitChat\Auth\IssuedLogin;
use ChitChat\Auth\LoginSessionRepository;
use ChitChat\Auth\SessionManager;
use ChitChat\Auth\UserRepository;
use ChitChat\Http\ApiException;
use ChitChat\Realtime\SseBatchGuard;
use ChitChat\Tests\Support\PushFixtures;
use ChitChat\Tests\Support\TestSession;

/** Request-time idle expiry of registered logins (#489): one stored rule, read-only, never "revoked". */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
final class LoginIdleExpiryTest extends DatabaseTestCase
{
    private const THIRTY_DAYS_WITH_GRACE = 30 * 86_400 + LoginSessionRepository::IDLE_GRACE_SECONDS;

    private TestSession $session;
    private LoginSessionRepository $logins;
    private AuthenticatedUser $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = new TestSession();
        $this->session->start();
        $this->logins = new LoginSessionRepository($this->pdo);
        $this->member = (new AuthService($this->pdo, $this->config))->register('Member', 'a very secure password', '127.0.0.1');
    }

    protected function tearDown(): void
    {
        $this->session->stop();
        parent::tearDown();
    }

    public function testAnExpiredLoginIsUnauthenticatedNotRevokedAndARequestCannotReviveIt(): void
    {
        $login = $this->signIn();
        $this->expire($login);
        $before = $this->column('idle_expires_at', $login);
        $hash = hash('sha256', $login->token);

        self::assertSame('authentication_required', $this->logins->invalidReason($this->member->id, $this->member->sessionVersion, $login->id, $hash));
        self::assertSame('authentication_required', $this->logins->invalidReason($this->member->id, $this->member->sessionVersion, $login->id, $hash, true));
        // currentUser() signs the holder out quietly: no session_revoked ("another device").
        self::assertNull(SessionManager::currentUser(new UserRepository($this->pdo)));
        self::assertArrayNotHasKey('auth', $_SESSION);
        // Request time only reads: the touch neither renewed the row nor retired it.
        self::assertSame($before, $this->column('idle_expires_at', $login));
        self::assertNull($this->column('revoked_at', $login));
        self::assertNull($this->column('revoked_reason', $login));
    }

    public function testIssuedAndTouchedLoginsAreStampedWithTheConfiguredPeriodPlusGrace(): void
    {
        $login = $this->signIn();
        self::assertEqualsWithDelta(self::THIRTY_DAYS_WITH_GRACE, $this->stampSeconds($login), 5);

        // A touch (at most every five minutes) renews the stamp from now.
        $this->pdo->exec("UPDATE login_sessions SET last_seen_at = clock_timestamp() - interval '10 minutes',
            idle_expires_at = clock_timestamp() + interval '1 hour' WHERE id = '{$login->id}'");
        self::assertSame($this->member->id, SessionManager::currentUser(new UserRepository($this->pdo))?->id);
        self::assertEqualsWithDelta(self::THIRTY_DAYS_WITH_GRACE, $this->stampSeconds($login), 5);

        // start() records SESSION_IDLE_DAYS; the next issued login uses it.
        SessionManager::start($this->configWith(['sessionIdleDays' => 7]));
        $week = $this->signIn();
        self::assertEqualsWithDelta(7 * 86_400 + LoginSessionRepository::IDLE_GRACE_SECONDS, $this->stampSeconds($week), 5);
    }

    public function testExpiredLoginsLeaveTheListButStillCountTowardsTheCapAndAreEvictedFirst(): void
    {
        $expired = $this->signIn();
        $this->expire($expired);
        for ($i = 1; $i < LoginSessionRepository::MAXIMUM_SESSIONS; $i++) $last = $this->signIn();

        // 49 live logins are listed; the expired one isn't, but it is still one of the 50.
        $listed = $this->logins->list($this->member, $last->id);
        self::assertCount(LoginSessionRepository::MAXIMUM_SESSIONS - 1, $listed);
        self::assertNotContains($expired->id, array_column($listed, 'id'));
        self::assertNull($this->column('revoked_at', $expired));

        // The 51st sign-in evicts it first (least recently used), even unconfirmed: the registry stays
        // bounded. It is recorded as idle, so its holder is still told to sign in.
        $newest = $this->signIn();
        self::assertSame('idle', $this->column('revoked_reason', $expired));
        self::assertSame('authentication_required', $this->reason($expired));
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM login_sessions WHERE revoked_at IS NOT NULL')->fetchColumn());
        self::assertCount(LoginSessionRepository::MAXIMUM_SESSIONS, $this->logins->list($this->member, $newest->id));
    }

    public function testEveryRetirementRecordsItsFirstReasonAndOnlyIdleSaysAuthenticationRequired(): void
    {
        $revoked = $this->signIn();
        $evictedLater = $this->signIn();
        $current = $this->signIn();
        $this->logins->revoke($this->member, $current->id, hash('sha256', $current->token), $revoked->id, '127.0.0.1');
        self::assertSame('revoked', $this->column('revoked_reason', $revoked));
        self::assertSame('session_revoked', $this->reason($revoked));

        // A same-browser replacement retires the replaced login.
        $replacement = $this->logins->issue($this->member);
        SessionManager::login($this->member, $replacement);
        self::assertSame('replaced', $this->column('revoked_reason', $current));

        // Sign-out.
        $this->logins->logout($this->member->id, $replacement->id, hash('sha256', $replacement->token));
        self::assertSame('signed_out', $this->column('revoked_reason', $replacement));

        // The cap evicts the least recently used live login.
        $this->pdo->exec("UPDATE login_sessions SET last_seen_at = clock_timestamp() - interval '1 day' WHERE id = '{$evictedLater->id}'");
        for ($i = 0; $i < LoginSessionRepository::MAXIMUM_SESSIONS; $i++) $this->signIn();
        self::assertSame('evicted', $this->column('revoked_reason', $evictedLater));
        self::assertSame('session_revoked', $this->reason($evictedLater));

        // The version trigger marks the rest invalidated and keeps every earlier reason.
        (new UserRepository($this->pdo))->bumpSessionVersion($this->member->id);
        self::assertSame('revoked', $this->column('revoked_reason', $revoked));
        self::assertSame('evicted', $this->column('revoked_reason', $evictedLater));
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM login_sessions WHERE revoked_at IS NULL OR revoked_reason IS NULL")->fetchColumn());
        self::assertSame(LoginSessionRepository::MAXIMUM_SESSIONS,
            (int) $this->pdo->query("SELECT COUNT(*) FROM login_sessions WHERE revoked_reason = 'invalidated'")->fetchColumn());

        // A row retired as idle (by the sweep) tells its holder to sign in, not "another device".
        $idle = $this->signInAs($this->fresh());
        $this->pdo->exec("UPDATE login_sessions SET revoked_at = clock_timestamp(), revoked_reason = 'idle' WHERE id = '{$idle->id}'");
        self::assertSame('authentication_required', $this->reason($idle, $this->fresh()));
    }

    public function testPushRegistrationAndTheEventStreamTreatAnExpiredLoginAsSignedOut(): void
    {
        $expired = $this->signIn();
        $hash = hash('sha256', $expired->token);
        PushFixtures::subscriptions($this->pdo)->subscribe($this->member, 'https://push.example/expired',
            PushFixtures::key(), PushFixtures::auth(), null, $hash);
        $this->expire($expired);
        $this->fails('authentication_required', fn () => $this->logins->requireBound($this->member, $hash));
        self::assertSame(['events' => [], 'reason' => 'session_invalidated'],
            (new SseBatchGuard($this->pdo))->filter($this->member, ['id' => $expired->id, 'hash' => $hash], []));

        // An explicitly revoked login keeps its existing answers.
        $revoked = $this->signIn();
        $current = $this->signIn();
        $this->logins->revoke($this->member, $current->id, hash('sha256', $current->token), $revoked->id, '127.0.0.1');
        $this->fails('session_revoked', fn () => $this->logins->requireBound($this->member, hash('sha256', $revoked->token)));
        self::assertSame(['events' => [], 'reason' => 'session_revoked'], (new SseBatchGuard($this->pdo))->filter(
            $this->member, ['id' => $revoked->id, 'hash' => hash('sha256', $revoked->token)], []));
    }

    private function signIn(): IssuedLogin
    {
        return $this->signInAs($this->member);
    }

    private function signInAs(AuthenticatedUser $user): IssuedLogin
    {
        $_SESSION = []; // A separate browser holder, not a same-browser replacement.
        $issued = $this->logins->issue($user, 'Mozilla/5.0 (Windows NT 10.0) Firefox/145.0');
        SessionManager::login($user, $issued);
        return $issued;
    }

    private function fresh(): AuthenticatedUser
    {
        $user = (new UserRepository($this->pdo))->findAuthenticatedById($this->member->id);
        self::assertNotNull($user);
        return $user;
    }

    private function expire(IssuedLogin $login): void
    {
        $this->pdo->exec("UPDATE login_sessions SET last_seen_at = clock_timestamp() - interval '31 days',
            idle_expires_at = clock_timestamp() - interval '1 minute' WHERE id = '{$login->id}'");
    }

    private function reason(IssuedLogin $login, ?AuthenticatedUser $user = null): ?string
    {
        $user ??= $this->member;
        return $this->logins->invalidReason($user->id, $user->sessionVersion, $login->id, hash('sha256', $login->token));
    }

    private function stampSeconds(IssuedLogin $login): float
    {
        return (float) $this->pdo->query("SELECT EXTRACT(EPOCH FROM idle_expires_at - last_seen_at) FROM login_sessions WHERE id = '{$login->id}'")->fetchColumn();
    }

    private function column(string $column, IssuedLogin $login): mixed
    {
        return $this->pdo->query("SELECT {$column} FROM login_sessions WHERE id = '{$login->id}'")->fetchColumn();
    }

    private function fails(string $code, callable $operation): void
    {
        try { $operation(); self::fail('Expected ' . $code); }
        catch (ApiException $exception) { self::assertSame($code, $exception->errorCode); }
    }
}
