<?php

declare(strict_types=1);

namespace ChitChat\Tests\Integration;

use ChitChat\Account\AvatarService;
use ChitChat\Admin\SystemSettingsService;
use ChitChat\Auth\AuthenticatedUser;
use ChitChat\Auth\AuthService;
use ChitChat\Auth\LoginSessionRepository;
use ChitChat\Auth\Oidc\ProviderGrantRevoker;
use ChitChat\Auth\Oidc\RevokeArgumentException;
use ChitChat\Auth\UserRepository;
use ChitChat\DirectMessage\DirectMessageAttachmentService;
use ChitChat\Http\ApiException;
use ChitChat\Upload\AttachmentService;
use ChitChat\Upload\IncomingFile;
use ChitChat\Upload\UploadTrustService;
use ChitChat\Tests\Support\TestScratch;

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
        $decided = $this->pdo->query("SELECT metadata_json->>'provider_trusted', metadata_json->>'steward_trusted' FROM audit_log WHERE action = 'system.upload_trust_decided'")?->fetchAll(\PDO::FETCH_NUM);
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

    public function testRevokingAccessEndsEverySignInAndStoresNothingSoTheNextSignInWorks(): void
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
            self::assertSame('session_revoked', $logins->invalidReason($member->id, $version, $login->id, hash('sha256', $login->token)));
        }
        self::assertNull($logins->invalidReason($other->id, $other->sessionVersion, $kept->id, hash('sha256', $kept->token)));
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM push_subscriptions')?->fetchColumn());

        // Nothing is stored: same session version, and a new sign-in is valid at once.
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

    public function testTheRevokeCommandExitsZeroForAnUnknownSubjectAndTwoForBadArguments(): void
    {
        $script = dirname(__DIR__, 2) . '/bin/chitchat-revoke';
        foreach ([[['nx-nobody', 'chitchat'], 0, 'Nothing to revoke'], [['nx-nobody', 'nope'], 2, 'Unknown grant'], [['only-one'], 2, 'Usage']] as [$arguments, $exit, $text]) {
            $process = proc_open([PHP_BINARY, $script, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, getenv());
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame($exit, proc_close($process), (string) $output);
            self::assertStringContainsString($text, (string) $output);
            self::assertStringNotContainsString('nx-nobody', (string) $output, 'The subject is never printed.');
        }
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
        $rows = $this->pdo->query("SELECT target_user_id, payload::text FROM realtime_events WHERE event_type = 'uploads_allowed_changed' ORDER BY id")?->fetchAll(\PDO::FETCH_NUM) ?: [];

        return array_map(static function (array $row): array {
            $payload = json_decode((string) $row[1], true, 4, JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            self::assertSame(['uploads_allowed'], array_keys($payload), 'Nothing about who or why.');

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
