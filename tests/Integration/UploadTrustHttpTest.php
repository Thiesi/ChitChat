<?php

declare(strict_types=1);

namespace ChitChat\Tests\Integration;

use ChitChat\Auth\AuthService;
use ChitChat\Auth\RegistrationChallenge;
use ChitChat\Tests\Support\PhpHttpFixture;
use ChitChat\Tests\Support\TestScratch;

/** moderation/upload-trust.php and account/avatar/import-save.php over real HTTP (#496): CSRF, guests, stewards. */
final class UploadTrustHttpTest extends DatabaseTestCase
{
    private string $baseUrl = '';
    /** @var array<string, string> */
    private array $cookies = [];
    /** @var array<string, string> */
    private array $csrf = [];

    private const TRUST = '/api/v1/moderation/upload-trust.php';
    private const IMPORT_SAVE = '/api/v1/account/avatar/import-save.php';

    public function testBothEndpointsNeedCsrfAndRefuseGuestsAndOnlyStewardsChangeTrust(): void
    {
        $auth = new AuthService($this->pdo, $this->config);
        $auth->register('Root', 'a very secure password', '127.0.0.1');
        $member = $auth->register('Member', 'correct horse battery staple', '127.0.0.2');
        $this->pdo->exec('UPDATE system_settings SET guest_access_enabled = TRUE, registration_rate_limit_max_attempts = 20, registration_min_fill_seconds = 0, registration_proof_of_work_bits = 4 WHERE id = 1');
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertIsResource($socket, $errorMessage);
        $address = stream_socket_get_name($socket, false);
        self::assertIsString($address);
        fclose($socket);
        $this->baseUrl = 'http://' . $address;
        $log = TestScratch::file('upload-trust-http-log');
        $sessions = TestScratch::directory('upload-trust-http-sessions');
        $process = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $sessions, '-S', $address, '-t', dirname(__DIR__, 2) . '/public'],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        try {
            PhpHttpFixture::waitUntilReady($process, $address, $log);
            $trust = ['user_id' => $member->id, 'trusted' => false];
            $crop = ['x' => 0, 'y' => 0, 'size' => 100];

            // A member: without the CSRF token, nothing; with it, not a steward, and no waiting picture.
            $this->login('member', 'Member', 'correct horse battery staple');
            foreach ([self::TRUST => $trust, self::IMPORT_SAVE => $crop] as $path => $payload) {
                self::assertSame([403, 'csrf_failed'], $this->error('member', $path, $payload, false), $path);
            }
            self::assertSame([403, 'forbidden'], $this->error('member', self::TRUST, $trust));
            self::assertSame([404, 'picture_not_found'], $this->error('member', self::IMPORT_SAVE, $crop));

            // A guest: refused by both endpoints, CSRF first; neither opts in to guests.
            $this->request('guest', '/api/v1/session.php');
            [$status] = $this->request('guest', '/api/v1/guest/start.php', $this->challenge('guest'));
            self::assertSame(201, $status);
            $guestId = (int) $this->pdo->query("SELECT id FROM users WHERE account_kind = 'guest'")?->fetchColumn();
            foreach ([self::TRUST => $trust, self::IMPORT_SAVE => $crop] as $path => $payload) {
                self::assertSame([403, 'csrf_failed'], $this->error('guest', $path, $payload, false), $path);
            }
            self::assertSame([403, 'guest_not_allowed'], $this->error('guest', self::TRUST, $trust));
            self::assertSame([403, 'guest_not_allowed'], $this->error('guest', self::IMPORT_SAVE, $crop));

            // The Super-Administrator, a steward: a member yes, a guest never.
            $this->login('root', 'Root', 'a very secure password');
            [$status, $body] = $this->request('root', self::TRUST, $trust);
            self::assertSame([200, ['steward' => false, 'provider' => false, 'uploads_allowed' => true]], [$status, $body['upload_trust'] ?? null]);
            self::assertSame([409, 'guest_upload_trust'], $this->error('root', self::TRUST, ['user_id' => $guestId, 'trusted' => true]));
            self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'moderation.upload_trust_changed'")?->fetchColumn());
        } finally {
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
            }
            proc_close($process);
            foreach ($this->cookies as $cookie) {
                TestScratch::remove($cookie);
            }
            TestScratch::remove($log);
            TestScratch::remove($sessions);
        }
    }

    private function login(string $client, string $username, string $password): void
    {
        $this->request($client, '/api/v1/session.php');
        self::assertSame(200, $this->request($client, '/api/v1/login.php', ['username' => $username, 'password' => $password])[0]);
    }

    /** @return array{challenge_nonce:string,challenge_solution:string} */
    private function challenge(string $client): array
    {
        [$status, $response] = $this->request($client, '/api/v1/guest/challenge.php');
        self::assertSame(200, $status);
        $challenge = $response['challenge'];
        self::assertIsArray($challenge);
        $solution = 0;
        while (!RegistrationChallenge::meetsDifficulty(hash('sha256', $challenge['nonce'] . ':' . $solution, true), $challenge['bits'])) {
            $solution++;
        }

        return ['challenge_nonce' => $challenge['nonce'], 'challenge_solution' => (string) $solution];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{int, ?string}
     */
    private function error(string $client, string $path, array $payload, bool $withCsrf = true): array
    {
        [$status, $body] = $this->request($client, $path, $payload, $withCsrf);

        return [$status, $body['error']['code'] ?? null];
    }

    /**
     * @param ?array<string, mixed> $payload
     * @return array{int, array<string, mixed>}
     */
    private function request(string $client, string $path, ?array $payload = null, bool $withCsrf = true): array
    {
        $cookie = $this->cookies[$client] ??= TestScratch::file('upload-trust-cookie-' . $client);
        $curl = curl_init($this->baseUrl . $path);
        self::assertNotFalse($curl);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $cookie,
            CURLOPT_COOKIEJAR => $cookie, CURLOPT_TIMEOUT => 10]);
        if ($payload !== null) {
            curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . ($withCsrf ? ($this->csrf[$client] ?? '') : '')]]);
        }
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        self::assertIsString($body, curl_error($curl));
        unset($curl); // Flush the cookie jar before the next request.
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        if (isset($decoded['csrf_token']) && is_string($decoded['csrf_token'])) {
            $this->csrf[$client] = $decoded['csrf_token'];
        }

        return [$status, $decoded];
    }
}
