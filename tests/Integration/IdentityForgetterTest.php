<?php

declare(strict_types=1);

namespace ChitChat\Tests\Integration;

use ChitChat\Auth\AuthService;
use ChitChat\Auth\LoginSessionRepository;
use ChitChat\Auth\Oidc\ForgetArgumentException;
use ChitChat\Auth\Oidc\IdentityForgetter;

/** The central login's forget hook (#441): bin/chitchat-oidc-forget. */
final class IdentityForgetterTest extends DatabaseTestCase
{
    public function testForgettingUnlinksTheIdentityAndEndsEverySignInButKeepsTheAccount(): void
    {
        $auth = new AuthService($this->pdo, $this->config);
        $member = $auth->register('Member', 'another secure password', '127.0.0.2');
        $other = $auth->register('Other', 'a different secure passphrase', '127.0.0.3');
        $this->connect($member->id, 'networkxxiii', 'nx-member');
        $this->connect($member->id, 'google', 'google-member');
        $this->connect($other->id, 'networkxxiii', 'nx-other');
        $logins = new LoginSessionRepository($this->pdo);
        $logins->issue($member);
        $logins->issue($member);
        $logins->issue($other);
        // #496: both hold the central login's upload trust; the member also a steward's.
        $this->pdo->exec("UPDATE users SET upload_trust_provider_at = NOW() WHERE id IN ({$member->id}, {$other->id})");
        $this->pdo->exec("UPDATE users SET upload_trust_steward = TRUE, upload_trust_steward_at = NOW() WHERE id = {$member->id}");

        $result = (new IdentityForgetter($this->pdo))->forget('networkxxiii', 'nx-member');
        self::assertSame(['forgotten' => true, 'user_id' => $member->id, 'last_sign_in_method' => false], $result);

        self::assertSame([['provider' => 'google', 'subject' => 'google-member'], ['provider' => 'networkxxiii', 'subject' => 'nx-other']],
            $this->pdo->query('SELECT provider, subject FROM user_identities ORDER BY provider, subject')?->fetchAll());
        self::assertSame(2, $this->countRows("SELECT COUNT(*) FROM login_sessions WHERE user_id = {$member->id} AND revoked_at IS NOT NULL"));
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM login_sessions WHERE user_id = {$other->id} AND revoked_at IS NOT NULL"));
        self::assertSame($member->sessionVersion + 1, $this->countRows("SELECT session_version FROM users WHERE id = {$member->id}"));
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM users WHERE id = {$member->id} AND account_state = 'active'"), 'The account stays.');
        // Trust from the forgotten provider goes with it; the steward's stays, and the other account keeps its own.
        $trust = new \ChitChat\Upload\UploadTrustService($this->pdo);
        self::assertSame(['steward' => true, 'provider' => false], $trust->state($member->id));
        self::assertSame(['steward' => null, 'provider' => true], $trust->state($other->id));

        $audit = $this->pdo->query("SELECT actor_user_id, subject_id, metadata_json::text AS metadata FROM audit_log WHERE action = 'account.identity_forgotten'")?->fetchAll();
        self::assertIsArray($audit);
        self::assertCount(1, $audit);
        self::assertNull($audit[0]['actor_user_id']);
        self::assertSame((string) $member->id, $audit[0]['subject_id']);
        // jsonb keeps no key order, so compare sorted.
        $metadata = json_decode((string) $audit[0]['metadata'], true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($metadata);
        ksort($metadata);
        self::assertSame(['last_sign_in_method' => false, 'provider' => 'networkxxiii', 'source' => 'cli'], $metadata, 'No subject in the audit.');

        // Again, or for a subject nobody has: nothing changes.
        foreach (['nx-member', 'nx-nobody'] as $subject) {
            self::assertSame(['forgotten' => false, 'user_id' => null, 'last_sign_in_method' => false],
                (new IdentityForgetter($this->pdo))->forget('networkxxiii', $subject));
        }
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action = 'account.identity_forgotten'"));
        self::assertSame($member->sessionVersion + 1, $this->countRows("SELECT session_version FROM users WHERE id = {$member->id}"));
    }

    public function testItSaysWhenThatWasTheOnlyWayToSignIn(): void
    {
        $user = (new AuthService($this->pdo, $this->config))->register('Member', 'another secure password', '127.0.0.2');
        $this->pdo->exec("UPDATE users SET has_password = FALSE WHERE id = {$user->id}");
        $this->connect($user->id, 'networkxxiii', 'nx-only');

        $result = (new IdentityForgetter($this->pdo))->forget('networkxxiii', 'nx-only');
        self::assertTrue($result['last_sign_in_method']);
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM users WHERE id = {$user->id}"), 'Deleting the account is not the hook\'s call.');
    }

    public function testBadArgumentsChangeNothing(): void
    {
        foreach ([['facebook', 'x'], ['networkxxiii', ''], ['networkxxiii', str_repeat('x', 256)]] as [$provider, $subject]) {
            try {
                (new IdentityForgetter($this->pdo))->forget($provider, $subject);
                self::fail("Expected bad arguments: {$provider}");
            } catch (ForgetArgumentException) {
            }
        }
        self::assertFalse($this->pdo->inTransaction());
    }

    public function testTheCommandReportsWithoutTheSubjectAndExitsByOutcome(): void
    {
        $user = (new AuthService($this->pdo, $this->config))->register('Member', 'another secure password', '127.0.0.2');
        $this->connect($user->id, 'networkxxiii', 'nx-secret-subject');

        [$status, $out, $error] = $this->runCommand('networkxxiii', 'nx-secret-subject');
        self::assertSame(0, $status, $error);
        self::assertStringContainsString("ChitChat account {$user->id}", $out);
        self::assertStringNotContainsString('nx-secret-subject', $out . $error);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM user_identities'));

        [$status, $out] = $this->runCommand('networkxxiii', 'nx-secret-subject');
        self::assertSame(0, $status, 'Repeating it is safe.');
        self::assertStringContainsString('Nothing to forget', $out);

        self::assertSame(2, $this->runCommand('facebook', 'x')[0]);
        self::assertSame(2, $this->runCommand('networkxxiii')[0]);

        // A broken configuration is not "bad arguments": exit 1, so the account tool retries.
        $this->connect($user->id, 'networkxxiii', 'nx-secret-subject');
        [$status, $out, $error] = $this->runCommand('networkxxiii', 'nx-secret-subject', environment: ['APP_ENV' => 'production', 'APP_ORIGIN' => 'http://chat.example']);
        self::assertSame(1, $status, $out . $error);
        self::assertStringNotContainsString('nx-secret-subject', $out . $error);
        self::assertStringNotContainsString('APP_ORIGIN', $error, 'No configuration detail in the output.');
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM user_identities'), 'Nothing was changed.');
    }

    private function connect(int $userId, string $provider, string $subject): void
    {
        $statement = $this->pdo->prepare('INSERT INTO user_identities (user_id, provider, subject) VALUES (:user_id, :provider, :subject)');
        self::assertNotFalse($statement);
        $statement->execute(['user_id' => $userId, 'provider' => $provider, 'subject' => $subject]);
    }

    private function countRows(string $sql): int
    {
        return (int) $this->pdo->query($sql)?->fetchColumn();
    }

    /**
     * @param array<string, string> $environment overrides
     * @return array{int, string, string} exit status, stdout, stderr
     */
    private function runCommand(string $provider, ?string $subject = null, array $environment = []): array
    {
        $arguments = $subject === null ? [$provider] : [$provider, $subject];
        $environment = [...getenv(), ...$environment];
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/chitchat-oidc-forget', ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2), $environment);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out, $error];
    }
}
