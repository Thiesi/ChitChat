<?php

declare(strict_types=1);

namespace ChitChat\Tests\Integration;

use ChitChat\Account\AvatarService;
use ChitChat\Admin\SystemSettingsService;
use ChitChat\Auth\AuthenticatedUser;
use ChitChat\Auth\AuthService;
use ChitChat\Auth\LoginSessionRepository;
use ChitChat\Auth\NativeAuth\NativeAuthEffects;
use ChitChat\Auth\NativeAuth\NativeAuthGuard;
use ChitChat\Auth\Oidc\ProviderGrantRevoker;
use ChitChat\Auth\Oidc\RevokeArgumentException;
use ChitChat\Auth\SessionManager;
use ChitChat\Auth\UserRepository;
use ChitChat\DirectMessage\DirectMessageAttachmentService;
use ChitChat\Http\ApiException;
use ChitChat\Upload\AttachmentService;
use ChitChat\Upload\IncomingFile;
use ChitChat\Upload\UploadTrustService;
use ChitChat\Tests\Support\TestScratch;
use ChitChat\Tests\Support\TestSession;

/** Uploads can require a trusted account (#496). */
final class UploadTrustTest extends DatabaseTestCase
{
    private AuthService $auth;
    private UploadTrustService $trust;
    private AuthenticatedUser $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->auth = new AuthService($this->pdo, $this->config);
        $this->trust = new UploadTrustService($this->pdo);
        // The first account is the Super-Administrator.
        $this->root = $this->reload($this->auth->register('Root', 'a very secure password', '127.0.0.1'));
    }

    public function testOffByDefaultNothingNeedsTrust(): void
    {
        $member = $this->member('Member');
        self::assertFalse($this->settings()['uploads_need_trust']);
        self::assertSame(['steward' => null, 'provider' => false], $this->trust->state($member->id));
        self::assertTrue($this->trust->allowedFor($member));
        self::assertNull($this->trust->allowedFor(null));
        $this->trust->assertMayUpload($member);
        self::assertSame(0, $this->events(), 'Nothing is announced while nothing changes.');
    }

    public function testSwitchingOnDecidesEveryUndecidedMemberProviderLinkedOnesByProviderTrust(): void
    {
        $plain = $this->member('Plain');
        $central = $this->member('Central');
        $both = $this->member('Both');
        $google = $this->member('Googler');
        $this->identity($central->id, 'networkxxiii', 'nx-central');
        $this->identity($both->id, 'networkxxiii', 'nx-both');
        $this->identity($both->id, 'google', 'g-both');
        $this->identity($google->id, 'google', 'g-only');

        $this->switch(true);

        self::assertSame(['steward' => true, 'provider' => false], $this->trust->state($plain->id));
        self::assertSame(['steward' => true, 'provider' => false], $this->trust->state($google->id), 'Google passes no grants.');
        self::assertSame(['steward' => true, 'provider' => false], $this->trust->state($this->root->id));
        // Linked to the central login, also linked to Google: the provider rule.
        self::assertSame(['steward' => false, 'provider' => true], $this->trust->state($central->id));
        self::assertSame(['steward' => false, 'provider' => true], $this->trust->state($both->id));
        foreach ([$plain, $central, $both, $google, $this->root] as $user) {
            self::assertTrue($this->trust->allowedFor($user), $user->username . ' keeps uploading.');
        }
        $decided = $this->pdo->query("SELECT metadata_json->>'provider_linked', metadata_json->>'steward_trusted' FROM audit_log WHERE action = 'system.upload_trust_decided'")?->fetchAll(\PDO::FETCH_NUM);
        self::assertSame([['2', '3']], $decided);
        // One broadcast, without a value; nobody's own value changed.
        self::assertSame([[null, null]], $this->eventRows());

        // Losing the central login's upload grant now takes effect.
        $this->trust->syncProvider('networkxxiii', 'nx-central', false, '127.0.0.3');
        self::assertFalse($this->trust->allowedFor($central));
        self::assertSame([$central->id, false], $this->eventRows()[1]);
    }

    public function testSwitchingOffAndOnAgainOnlyDecidesAccountsCreatedWhileOff(): void
    {
        $early = $this->member('Early');
        $this->switch(true);
        self::assertTrue($this->trust->state($early->id)['steward']);

        // Created while on: not trusted.
        $during = $this->member('During');
        self::assertSame(['steward' => false, 'provider' => false], $this->trust->state($during->id));
        self::assertFalse($this->trust->allowedFor($during));
        try {
            $this->trust->assertMayUpload($during);
            self::fail('An untrusted account must not upload.');
        } catch (ApiException $exception) {
            self::assertSame([403, 'upload_trust_required'], [$exception->status, $exception->errorCode]);
        }
        // A steward stops trusting an early account.
        $this->trust->setSteward($this->root, $early->id, false, '127.0.0.1');
        self::assertFalse($this->trust->allowedFor($early));

        // Off: no trust changes, everyone uploads.
        $this->switch(false);
        self::assertSame(['steward' => false, 'provider' => false], $this->trust->state($during->id));
        self::assertSame(['steward' => false, 'provider' => false], $this->trust->state($early->id));
        self::assertTrue($this->trust->allowedFor($during));
        $whileOff = $this->member('WhileOff');
        self::assertSame(['steward' => null, 'provider' => false], $this->trust->state($whileOff->id));

        // On again: only the account created while off is decided.
        $this->switch(true);
        self::assertTrue($this->trust->allowedFor($whileOff));
        self::assertFalse($this->trust->allowedFor($during), 'An earlier on-period account stays untrusted.');
        self::assertFalse($this->trust->allowedFor($early), "A steward's 'not trusted' is never undone by a switch.");

        // Saving the same value again decides and announces nothing.
        $before = $this->events();
        $this->switch(true);
        self::assertSame($before, $this->events());
        self::assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'system.upload_trust_decided'")?->fetchColumn());
    }

    public function testTheThreeUploadPathsRefuseBeforeStoringAnything(): void
    {
        $this->switch(true);
        $untrusted = $this->member('Untrusted');
        $peer = $this->member('Peer');
        $path = TestScratch::file('upload-trust-file', 'hello');
        try {
            $attempts = [
                'room' => fn () => (new AttachmentService($this->pdo, $this->config))
                    ->upload($untrusted, 1, IncomingFile::forTesting('a.txt', $path), '', '127.0.0.9'),
                'direct message' => fn () => (new DirectMessageAttachmentService($this->pdo, $this->config))
                    ->upload($untrusted, $peer->id, IncomingFile::forTesting('a.txt', $path), '', '127.0.0.9'),
                'profile picture' => fn () => (new AvatarService($this->pdo, $this->config))
                    ->upload($untrusted, IncomingFile::forTesting('a.png', $path), '127.0.0.9'),
            ];
            foreach ($attempts as $case => $attempt) {
                try {
                    $attempt();
                    self::fail("The {$case} upload must be refused.");
                } catch (ApiException $exception) {
                    self::assertSame([403, 'upload_trust_required'], [$exception->status, $exception->errorCode], $case);
                }
            }
            self::assertFileExists($path, 'The file was never moved into storage.');
            self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM attachments')?->fetchColumn());
            self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM users WHERE avatar_key IS NOT NULL')?->fetchColumn());
        } finally {
            TestScratch::remove($path);
        }
    }

    public function testStewardsChangeTrustAuditedAndAnnouncedOnlyWhenItMatters(): void
    {
        $member = $this->member('Member');
        $other = $this->member('Other');

        foreach ([
            'not a steward' => [$other, $member->id, 403, 'forbidden'],
            'yourself' => [$this->root, $this->root->id, 409, 'own_upload_trust'],
            'nobody' => [$this->root, 999_999, 404, 'user_not_found'],
        ] as $case => [$actor, $target, $status, $code]) {
            try {
                $this->trust->setSteward($actor, $target, true, '127.0.0.1');
                self::fail("Expected a refusal: {$case}");
            } catch (ApiException $exception) {
                self::assertSame([$status, $code], [$exception->status, $exception->errorCode], $case);
            }
        }

        // While off, a steward may prepare: audited, but nobody's permission changes.
        self::assertSame(['steward' => true, 'provider' => false, 'uploads_allowed' => true],
            $this->trust->setSteward($this->root, $member->id, true, '127.0.0.1'));
        self::assertSame(0, $this->events());
        // The same decision again is not audited.
        $this->trust->setSteward($this->root, $member->id, true, '127.0.0.1');
        self::assertSame(1, $this->audits('moderation.upload_trust_changed'));

        $this->switch(true);
        $base = $this->events();
        self::assertSame(['steward' => false, 'provider' => false, 'uploads_allowed' => false],
            $this->trust->setSteward($this->root, $member->id, false, '127.0.0.1'));
        self::assertSame([$member->id, false], $this->eventRows()[$base]);
        $metadata = $this->pdo->query("SELECT metadata_json->>'trusted' FROM audit_log WHERE action = 'moderation.upload_trust_changed' ORDER BY id DESC LIMIT 1")?->fetchColumn();
        self::assertSame('false', $metadata);
        // The event reaches only that account.
        $seen = static fn (array $events): array => array_values(array_filter($events,
            static fn ($event): bool => $event->type === 'uploads_allowed_changed' && $event->payload['uploads_allowed'] !== null));
        self::assertCount(1, $seen((new \ChitChat\Realtime\EventRepository($this->pdo))->visibleAfter($member, 0)));
        self::assertCount(0, $seen((new \ChitChat\Realtime\EventRepository($this->pdo))->visibleAfter($other, 0)));
    }

    public function testProviderSyncChangesOnlyTheConnectedAccountAndOnlyWhenTheGrantChanges(): void
    {
        $member = $this->member('Member');
        $this->identity($member->id, 'networkxxiii', 'nx-member');
        $this->identity($member->id, 'google', 'g-member');

        $this->trust->syncProvider('networkxxiii', 'nx-member', true, '127.0.0.2');
        self::assertSame(['steward' => null, 'provider' => true], $this->trust->state($member->id));
        $this->trust->syncProvider('networkxxiii', 'nx-member', true, '127.0.0.2');
        self::assertSame(1, $this->audits('auth.provider_upload_grant_synced'), 'A no-op sync is not audited.');
        // Google passes no grants, and an unknown subject has no account.
        $this->trust->syncProvider('google', 'g-member', false, '127.0.0.2');
        $this->trust->syncProvider('networkxxiii', 'nx-nobody', false, '127.0.0.2');
        self::assertSame(['steward' => null, 'provider' => true], $this->trust->state($member->id));
        self::assertSame(0, $this->events(), 'While off, the permission never changes.');

        $this->trust->syncProvider('networkxxiii', 'nx-member', false, '127.0.0.2');
        self::assertSame(['steward' => null, 'provider' => false], $this->trust->state($member->id));
        self::assertSame(2, $this->audits('auth.provider_upload_grant_synced'));
    }

    public function testRevokingAccessEndsEverySignInAndBlocksNothingSoTheNextSignInWorks(): void
    {
        $member = $this->member('Member');
        $this->identity($member->id, 'networkxxiii', 'nx-member');
        $logins = new LoginSessionRepository($this->pdo);
        $first = $logins->issue($member);
        $second = $logins->issue($member);
        $other = $this->member('Other');
        $kept = $logins->issue($other);
        $this->pdo->prepare("INSERT INTO push_subscriptions (user_id, endpoint, p256dh_key, auth_key, session_version, session_binding_hash, delivery_binding)
            VALUES (?, 'https://push.example/1', 'p', 'a', ?, ?, ?)")
            ->execute([$member->id, $member->sessionVersion, hash('sha256', $first->token), hash('sha256', 'delivery')]);
        $version = $member->sessionVersion;

        $revoker = new ProviderGrantRevoker($this->pdo);
        $result = $revoker->revoke('nx-member', 'chitchat');
        self::assertSame(['user_id' => $member->id, 'provider' => 'networkxxiii', 'logins' => 2, 'push_subscriptions' => 1,
            'upload_trust_removed' => false], $result);
        foreach ([$first, $second] as $login) {
            // Ended by the provider: asked to sign in again, not told about another device.
            self::assertSame('authentication_required', $logins->invalidReason($member->id, $version, $login->id, hash('sha256', $login->token)));
            self::assertSame('provider_revoked', $this->pdo->query("SELECT revoked_reason FROM login_sessions WHERE id = '{$login->id}'")?->fetchColumn());
        }
        self::assertNull($logins->invalidReason($other->id, $other->sessionVersion, $kept->id, hash('sha256', $kept->token)));
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM push_subscriptions')?->fetchColumn());

        // Nothing blocks the account: same session version, and a new sign-in is valid at once.
        $fresh = $this->reload($member);
        self::assertSame($version, $fresh->sessionVersion);
        $next = $logins->issue($fresh);
        self::assertNull($logins->invalidReason($fresh->id, $fresh->sessionVersion, $next->id, hash('sha256', $next->token)));

        // Again: it ends the new sign-in too. An unknown subject: nothing at all.
        self::assertSame(1, $revoker->revoke('nx-member', 'chitchat')['logins']);
        self::assertNull($revoker->revoke('nx-nobody', 'chitchat')['user_id']);
        self::assertSame(2, $this->audits('auth.provider_access_revoked'));
    }

    public function testRevokingTheUploadGrantRemovesOnlyProviderTrust(): void
    {
        $member = $this->member('Member');
        $this->identity($member->id, 'networkxxiii', 'nx-member');
        $this->switch(true);
        $this->trust->setSteward($this->root, $member->id, true, '127.0.0.1');
        self::assertSame(['steward' => true, 'provider' => true], $this->trust->state($member->id));

        $revoker = new ProviderGrantRevoker($this->pdo);
        self::assertTrue($revoker->revoke('nx-member', 'chitchat-uploads')['upload_trust_removed']);
        self::assertSame(['steward' => true, 'provider' => false], $this->trust->state($member->id));
        self::assertTrue($this->trust->allowedFor($member), "The steward's trust stays.");
        self::assertFalse($revoker->revoke('nx-member', 'chitchat-uploads')['upload_trust_removed'], 'Safe to repeat.');
        self::assertSame(1, $this->audits('auth.provider_upload_grant_revoked'));

        foreach ([['', 'chitchat'], ["nx\n", 'chitchat'], [str_repeat('x', 256), 'chitchat'], ['nx-member', 'uploads'], ['nx-member', 'ChitChat']] as [$subject, $grant]) {
            try {
                ProviderGrantRevoker::validate($subject, $grant);
                self::fail('Expected bad arguments: ' . json_encode([$subject, $grant]));
            } catch (RevokeArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSwitchingOnKeepsAnAnswerTheProviderAlreadyGave(): void
    {
        // Linked, and the central login said "not held" at a sign-in while off.
        $synced = $this->member('Synced');
        $this->identity($synced->id, 'networkxxiii', 'nx-synced');
        $this->trust->syncProvider('networkxxiii', 'nx-synced', false, '127.0.0.2');
        // Linked, never synced, and the grant was revoked while off: a no-op for trust, but an answer.
        $revoked = $this->member('Revoked');
        $this->identity($revoked->id, 'networkxxiii', 'nx-revoked');
        self::assertFalse((new ProviderGrantRevoker($this->pdo))->revoke('nx-revoked', 'chitchat-uploads')['upload_trust_removed']);
        // Linked and never answered for: the backfill applies.
        $silent = $this->member('Silent');
        $this->identity($silent->id, 'networkxxiii', 'nx-silent');

        $this->switch(true);

        self::assertSame(['steward' => false, 'provider' => false], $this->trust->state($synced->id));
        self::assertSame(['steward' => false, 'provider' => false], $this->trust->state($revoked->id));
        self::assertSame(['steward' => false, 'provider' => true], $this->trust->state($silent->id));
        self::assertFalse($this->trust->allowedFor($synced));
        self::assertFalse($this->trust->allowedFor($revoked));
        self::assertTrue($this->trust->allowedFor($silent));
        $decided = $this->pdo->query("SELECT metadata_json->>'provider_linked', metadata_json->>'steward_trusted' FROM audit_log WHERE action = 'system.upload_trust_decided'")?->fetchAll(\PDO::FETCH_NUM);
        self::assertSame([['3', '1']], $decided);

        // On, off, a "not held" sync while off, on again: the answer stands for a new account too.
        $this->switch(false);
        $late = $this->member('Late');
        $this->identity($late->id, 'networkxxiii', 'nx-late');
        $this->trust->syncProvider('networkxxiii', 'nx-late', false, '127.0.0.2');
        $this->switch(true);
        self::assertSame(['steward' => false, 'provider' => false], $this->trust->state($late->id));
        self::assertFalse($this->trust->allowedFor($late));
    }

    public function testACentralLoginSignUpWithoutTheGrantWhileOffGetsNoTrustAtSwitchOn(): void
    {
        // The open-sign-up sequence: accounts made through the central login while the setting is off.
        $without = $this->auth->registerWithProvider('Without', 'networkxxiii', 'nx-without', '127.0.0.7', uploadsGrant: false);
        $with = $this->auth->registerWithProvider('WithGrant', 'networkxxiii', 'nx-with', '127.0.0.8', uploadsGrant: true);
        self::assertNotNull($this->pdo->query("SELECT upload_trust_provider_synced_at FROM users WHERE id = {$without->id}")?->fetchColumn());

        $this->switch(true);

        self::assertSame(['steward' => false, 'provider' => false], $this->trust->state($without->id));
        self::assertFalse($this->trust->allowedFor($this->reload($without)));
        self::assertSame(['steward' => false, 'provider' => true], $this->trust->state($with->id));
        self::assertTrue($this->trust->allowedFor($this->reload($with)));
    }

    public function testTheGateIsCheckedAgainInsideTheUploadTransaction(): void
    {
        $this->switch(true);
        $member = $this->member('Member');
        $peer = $this->member('Peer');
        $this->trust->setSteward($this->root, $member->id, true, '127.0.0.1');
        $config = $this->config;
        // A connection on which a steward stops trusting the member after the first check, just
        // as the upload's own transaction begins.
        $racing = new class (sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=%s', $config->databaseHost, $config->databasePort,
            $config->databaseName, $config->databaseSslMode), $config->databaseUser, $config->databasePassword, $member->id) extends \PDO {
            public bool $revoked = false;

            public function __construct(string $dsn, string $user, string $password, private int $memberId)
            {
                parent::__construct($dsn, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC, \PDO::ATTR_EMULATE_PREPARES => false]);
            }

            public function beginTransaction(): bool
            {
                if (!$this->revoked) {
                    $this->revoked = true;
                    parent::exec("UPDATE users SET upload_trust_steward = FALSE WHERE id = {$this->memberId}");
                }

                return parent::beginTransaction();
            }
        };
        $path = TestScratch::file('upload-trust-race', 'hello from a racing upload');
        try {
            (new DirectMessageAttachmentService($racing, $this->config))
                ->upload($member, $peer->id, IncomingFile::forTesting('notes.txt', $path), '', '127.0.0.9');
            self::fail('Trust withdrawn during the upload must still refuse it.');
        } catch (ApiException $exception) {
            self::assertSame([403, 'upload_trust_required'], [$exception->status, $exception->errorCode]);
        } finally {
            TestScratch::remove($path);
        }
        self::assertTrue($racing->revoked, 'The first check passed and the transaction began.');
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM direct_messages')?->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM direct_message_attachments')?->fetchColumn());
    }

    public function testProviderTrustCountsOnlyWhileTheProviderIsConnectedAndSuperAdministratorsAlwaysUpload(): void
    {
        $member = $this->member('Member');
        $this->identity($member->id, 'networkxxiii', 'nx-member');
        $this->switch(true);
        self::assertTrue($this->trust->allowedFor($member));

        // The identity goes without the trust being cleared (a forget racing the switch, say).
        $this->pdo->exec("DELETE FROM user_identities WHERE user_id = {$member->id}");
        self::assertNotNull($this->pdo->query("SELECT upload_trust_provider_at FROM users WHERE id = {$member->id}")?->fetchColumn());
        self::assertSame(['steward' => false, 'provider' => false], $this->trust->state($member->id));
        self::assertFalse($this->trust->allowedFor($member), 'Orphaned provider trust counts for nothing.');
        $row = (new \ChitChat\Admin\UserDirectoryService($this->pdo))->page($this->root)['users'];
        $listed = array_values(array_filter($row, static fn (array $user): bool => $user['id'] === $member->id));
        self::assertSame(['steward' => false, 'provider' => false], $listed[0]['upload_trust'] ?? null);
        // Google passes no grants, so it doesn't revive it.
        $this->identity($member->id, 'google', 'g-member');
        self::assertFalse($this->trust->allowedFor($member));

        // A Super-Administrator always may, whatever the trust says.
        $this->pdo->exec("UPDATE users SET upload_trust_steward = FALSE WHERE id = {$this->root->id}");
        self::assertTrue($this->trust->allowedFor($this->root));
        $this->trust->assertMayUpload($this->root);
    }

    public function testStewardsFollowTheModerationRankRuleAndGuestsNeverUpload(): void
    {
        $member = $this->member('Member');
        $admin = $this->member('Admin');
        $moderator = $this->member('Moderator');
        $this->pdo->exec("INSERT INTO user_roles (user_id, role) VALUES ({$admin->id}, 'admin'), ({$moderator->id}, 'global_moderator')");
        $admin = $this->reload($admin);
        $moderator = $this->reload($moderator);

        foreach ([
            'a moderator on an administrator' => [$moderator, $admin],
            'a moderator on the Super-Administrator' => [$moderator, $this->root],
            'an administrator on the Super-Administrator' => [$admin, $this->root],
        ] as $case => [$actor, $target]) {
            try {
                $this->trust->setSteward($actor, $target->id, false, '127.0.0.1');
                self::fail("Expected a refusal: {$case}");
            } catch (ApiException $exception) {
                self::assertSame([403, 'forbidden'], [$exception->status, $exception->errorCode], $case);
            }
        }
        self::assertSame(['steward' => null, 'provider' => false], $this->trust->state($admin->id), 'Nothing changed.');
        self::assertFalse($this->trust->setSteward($this->root, $admin->id, false, '127.0.0.1')['steward']);
        self::assertTrue($this->trust->setSteward($moderator, $member->id, true, '127.0.0.1')['steward']);

        $this->pdo->exec('UPDATE system_settings SET guest_access_enabled = TRUE WHERE id = 1');
        $guest = (new \ChitChat\Auth\GuestService($this->pdo))->start('10.0.0.1');
        try {
            $this->trust->setSteward($this->root, $guest->id, true, '127.0.0.1');
            self::fail('A guest has no upload trust.');
        } catch (ApiException $exception) {
            self::assertSame([409, 'guest_upload_trust'], [$exception->status, $exception->errorCode]);
        }
        // Whether or not the setting is on.
        foreach ([false, true] as $on) {
            $this->switch($on);
            self::assertFalse($this->trust->allowedFor($guest));
            try {
                $this->trust->assertMayUpload($guest);
                self::fail('A guest never uploads.');
            } catch (ApiException $exception) {
                self::assertSame([403, 'guest_not_allowed'], [$exception->status, $exception->errorCode]);
            }
        }
    }

    public function testRevokingAccessStopsSignInsAlreadyInFlight(): void
    {
        $member = $this->member('Member');
        $this->identity($member->id, 'networkxxiii', 'nx-member');
        $users = new UserRepository($this->pdo);
        $session = new TestSession();
        $session->start();
        try {
            // A second-factor step that started before the revoke can't finish.
            SessionManager::beginMfaLogin($member, '127.0.0.5', 300);
            self::assertSame($member->id, SessionManager::pendingMfaUser($users)->id);
            // An app sign-in staged before the revoke, waiting for its exchange.
            $staged = $this->nativeTransaction($member);

            (new ProviderGrantRevoker($this->pdo))->revoke('nx-member', 'chitchat');

            try {
                SessionManager::pendingMfaUser($users);
                self::fail('A second factor begun before the revoke must not finish.');
            } catch (ApiException $exception) {
                self::assertSame([401, 'authentication_required'], [$exception->status, $exception->errorCode]);
            }
            $row = $this->pdo->query("SELECT phase, error_code, active::int AS active, code_hash FROM native_auth_transactions WHERE id = '{$staged['id']}'")?->fetch();
            self::assertSame(['phase' => 'cancelled', 'error_code' => 'account_changed', 'active' => 0, 'code_hash' => null], $row);
            // Even a row the revoke didn't catch can't complete for this account.
            $guard = new NativeAuthGuard($this->pdo, $this->config);
            try {
                $guard->account($staged);
                self::fail('An app sign-in begun before the revoke must not finish.');
            } catch (ApiException $exception) {
                self::assertSame('account_changed', $exception->errorCode);
            }

            // Checked again under the account lock where the login is issued: a second factor
            // begun with the account as it was before the revoke gets no login, and lets go.
            SessionManager::beginMfaLogin($member, '127.0.0.5', 300);
            try {
                (new LoginSessionRepository($this->pdo))->issue($this->reload($member));
                self::fail('A login must not be issued for a second factor begun before the revoke.');
            } catch (ApiException $exception) {
                self::assertSame([401, 'authentication_required'], [$exception->status, $exception->errorCode]);
            }
            self::assertArrayNotHasKey('pending_mfa', $_SESSION);

            // Nothing blocks the account: a sign-in that starts afterwards works.
            $member = $this->reload($member);
            SessionManager::beginMfaLogin($member, '127.0.0.5', 300);
            self::assertSame($member->id, SessionManager::pendingMfaUser($users)->id);
            self::assertSame($member->id, (new LoginSessionRepository($this->pdo))->issue($member)->userId);
            $later = $staged;
            $later['created_at'] = (string) $this->pdo->query('SELECT clock_timestamp()')?->fetchColumn();
            self::assertSame($member->id, $guard->account($later)?->id);
        } finally {
            $session->stop();
        }
    }

    public function testTheAppLinkAppliesTheGrantInsideItsOwnTransaction(): void
    {
        $member = $this->member('Member');
        $this->switch(true);
        $this->trust->setSteward($this->root, $member->id, false, '127.0.0.1');
        self::assertFalse($this->trust->allowedFor($member));
        $session = new TestSession();
        $session->start();
        try {
            SessionManager::establishPrivilegedStepUp($member, 'password');
            $row = ['id' => str_repeat('L', 43), 'purpose' => 'link', 'provider' => 'networkxxiii', 'user_id' => $member->id,
                'user_version' => $member->sessionVersion, 'picture' => null,
                'created_at' => (string) $this->pdo->query('SELECT clock_timestamp()')?->fetchColumn(),
                'expires_at' => (string) $this->pdo->query("SELECT clock_timestamp() + interval '5 minutes'")?->fetchColumn()];
            $this->pdo->beginTransaction();
            (new NativeAuthEffects($this->pdo, $this->config))->apply($row,
                ['subject' => 'nx-linked', 'auth_time' => null, 'started_at' => time(), 'uploads_grant' => true], '127.0.0.6');
            self::assertTrue($this->pdo->inTransaction(), 'The sync joined the link transaction.');
            $this->pdo->rollBack();
            self::assertFalse($this->trust->allowedFor($member), 'Rolled back with the link.');

            $this->pdo->beginTransaction();
            (new NativeAuthEffects($this->pdo, $this->config))->apply($row,
                ['subject' => 'nx-linked', 'auth_time' => null, 'started_at' => time(), 'uploads_grant' => true], '127.0.0.6');
            $this->pdo->commit();
        } finally {
            $session->stop();
        }
        self::assertSame(['steward' => false, 'provider' => true], $this->trust->state($member->id));
        self::assertTrue($this->trust->allowedFor($member));
        self::assertSame([$member->id, true], $this->eventRows()[count($this->eventRows()) - 1]);
    }

    public function testTheRevokeCommandExitsZeroForAnUnknownSubjectTwoForBadArgumentsAndOneOtherwise(): void
    {
        $script = dirname(__DIR__, 2) . '/bin/chitchat-revoke';
        // The last: a database it can't reach, so nothing was changed (retry).
        foreach ([[['nx-nobody', 'chitchat'], 0, 'Nothing to revoke', []], [['nx-nobody', 'nope'], 2, 'Unknown grant', []],
            [['only-one'], 2, 'Usage', []], [['nx-nobody', 'chitchat'], 1, 'Revoking the grant failed', ['DB_HOST' => '127.0.0.1', 'DB_PORT' => '1']]]
            as [$arguments, $exit, $text, $environment]) {
            $process = proc_open([PHP_BINARY, $script, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [...getenv(), ...$environment]);
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame($exit, proc_close($process), (string) $output);
            self::assertStringContainsString($text, (string) $output);
            self::assertStringNotContainsString('nx-nobody', (string) $output, 'The subject is never printed.');
        }
    }


    /** @return array<string, mixed> an app sign-in staged for the account, as the repository reads it */
    private function nativeTransaction(AuthenticatedUser $user): array
    {
        $hex = static fn (string $seed): string => hash('sha256', $seed);
        $id = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='); // A valid transaction token.
        $this->pdo->prepare(<<<'SQL'
INSERT INTO native_auth_transactions (id, native_binding_hash, state_hash, code_challenge, client_id, redirect_uri, config_hash,
    provider, purpose, user_id, user_version, phase, code_hash, code_expires_at, expires_at)
VALUES (:id, :binding, :state, :challenge, 'de.networkxxiii.chitchat', 'chitchat://auth', :config, 'networkxxiii', 'login',
    :user_id, :version, 'staged', :code, clock_timestamp() + interval '2 minutes', clock_timestamp() + interval '5 minutes')
SQL)->execute(['id' => $id, 'binding' => $hex('binding'), 'state' => $hex('state'), 'challenge' => str_repeat('C', 43),
            'config' => $hex('config'), 'user_id' => $user->id, 'version' => $user->sessionVersion, 'code' => $hex('code')]);
        $row = (new \ChitChat\Auth\NativeAuth\NativeAuthRepository($this->pdo))->find($id);
        self::assertIsArray($row);

        return $row;
    }

    private function member(string $username): AuthenticatedUser
    {
        return $this->reload($this->auth->register($username, 'correct horse battery staple', '127.0.0.5'));
    }

    private function reload(AuthenticatedUser $user): AuthenticatedUser
    {
        $fresh = (new UserRepository($this->pdo))->findAuthenticatedById($user->id);
        self::assertNotNull($fresh);

        return $fresh;
    }

    private function identity(int $userId, string $provider, string $subject): void
    {
        $this->pdo->prepare('INSERT INTO user_identities (user_id, provider, subject) VALUES (?, ?, ?)')->execute([$userId, $provider, $subject]);
    }

    private function switch(bool $on): void
    {
        $s = $this->settings();
        (new SystemSettingsService($this->pdo, $this->config))->update(
            actor: $this->root,
            registrationEnabled: (bool) $s['registration_enabled'],
            mfaRequiredForAdminRoles: (bool) $s['mfa_required_for_admin_roles'],
            roomMessageRetentionDays: (int) $s['room_message_retention_days'],
            directMessageRetentionDays: (int) $s['direct_message_retention_days'],
            auditRetentionDays: (int) $s['audit_retention_days'],
            deletedAttachmentRetentionDays: (int) $s['deleted_attachment_retention_days'],
            orphanAttachmentGraceHours: (int) $s['orphan_attachment_grace_hours'],
            realtimeEventRetentionHours: (int) $s['realtime_event_retention_hours'],
            loginAttemptRetentionDays: (int) $s['login_attempt_retention_days'],
            ipAddress: '127.0.0.1',
            uploadsNeedTrust: $on,
        );
    }

    /** @return array<string, bool|int|string> */
    private function settings(): array
    {
        return (new SystemSettingsService($this->pdo, $this->config))->get($this->root);
    }

    private function events(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM realtime_events WHERE event_type = 'uploads_allowed_changed'")?->fetchColumn();
    }

    /** @return list<array{0:?int, 1:?bool}> target and uploads_allowed, oldest first */
    private function eventRows(): array
    {
        $rows = $this->pdo->query("SELECT target_user_id, payload::text, actor_user_id FROM realtime_events WHERE event_type = 'uploads_allowed_changed' ORDER BY id")?->fetchAll(\PDO::FETCH_NUM) ?: [];

        return array_map(static function (array $row): array {
            $payload = json_decode((string) $row[1], true, 4, JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            self::assertSame(['uploads_allowed'], array_keys($payload), 'Nothing about who or why.');
            self::assertNull($row[2], 'The event names no actor: actor_user_id would reach the client.');

            return [$row[0] === null ? null : (int) $row[0], $payload['uploads_allowed']];
        }, $rows);
    }

    private function audits(string $action): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM audit_log WHERE action = ?');
        $statement->execute([$action]);

        return (int) $statement->fetchColumn();
    }
}
