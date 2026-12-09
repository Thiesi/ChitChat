<?php

declare(strict_types=1);

namespace ChitChat\Tests\Integration;

use ChitChat\Auth\AuthService;
use ChitChat\Tests\Support\PhpHttpFixture;
use ChitChat\Tests\Support\TestScratch;

/**
 * An idled-out login over real HTTP (#489): the holder is told to sign in (401 authentication_required,
 * session.php user null), never "signed out from another device", even though its PHP session still exists.
 */
final class LoginIdleExpiryHttpTest extends DatabaseTestCase
{
    private string $base;
    /** @var array<string,string> */
    private array $cookies = [];
    /** @var array<string,string> */
    private array $csrf = [];

    public function testAnIdledOutLoginIsSignedOutQuietlyAndOtherDevicesKeepTheirs(): void
    {
        (new AuthService($this->pdo, $this->config))->register('Member', 'a very secure password', '127.0.0.1');
        $socket = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
        self::assertIsResource($socket, $message);
        $address = stream_socket_get_name($socket, false);
        self::assertIsString($address);
        fclose($socket);
        $this->base = 'http://' . $address;
        $log = TestScratch::file('idle-login-http-log');
        $sessions = TestScratch::directory('idle-login-http-sessions');
        $process = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $sessions, '-d', 'session.gc_probability=0',
            '-S', $address, '-t', dirname(__DIR__, 2) . '/public'],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        try {
            PhpHttpFixture::waitUntilReady($process, $address, $log);
            foreach (['phone', 'laptop'] as $jar) {
                self::assertSame(200, $this->request($jar, '/api/v1/session.php')[0]);
                self::assertSame(200, $this->request($jar, '/api/v1/login.php',
                    ['username' => 'Member', 'password' => 'a very secure password'])[0]);
            }
            $phone = $this->request('phone', '/api/v1/account/sessions/list.php')[1]['sessions'][0]['id'];
            self::assertIsString($phone);

            // The phone was put away for longer than SESSION_IDLE_DAYS. Its PHP session survives
            // (no garbage collection here), so only the registry can end it.
            $statement = $this->pdo->prepare("UPDATE login_sessions SET last_seen_at = clock_timestamp() - interval '31 days',
                idle_expires_at = clock_timestamp() - interval '1 minute' WHERE id = :id");
            $statement->execute(['id' => $phone]);

            [$status, $refused] = $this->request('phone', '/api/v1/account/sessions/list.php');
            self::assertSame(401, $status);
            self::assertSame('authentication_required', $refused['error']['code']);
            self::assertNull($this->request('phone', '/api/v1/session.php')[1]['user']);

            [$status, $list] = $this->request('laptop', '/api/v1/account/sessions/list.php');
            self::assertSame(200, $status);
            self::assertCount(1, $list['sessions']);
            self::assertNotSame($phone, $list['sessions'][0]['id']);
            // Request time only reads; the maintenance sweep retires the row.
            self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM login_sessions WHERE revoked_at IS NOT NULL')->fetchColumn());
        } finally {
            if (proc_get_status($process)['running']) proc_terminate($process);
            proc_close($process);
            TestScratch::remove($log);
            TestScratch::remove($sessions);
            foreach ($this->cookies as $cookie) TestScratch::remove($cookie);
        }
    }

    /** @return array{int,array<string,mixed>} */
    private function request(string $jar, string $path, ?array $payload = null): array
    {
        $cookie = $this->cookies[$jar] ??= TestScratch::file('idle-login-cookie-' . $jar);
        $curl = curl_init($this->base . $path);
        self::assertNotFalse($curl);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $cookie,
            CURLOPT_COOKIEJAR => $cookie, CURLOPT_TIMEOUT => 10]);
        if ($payload !== null) curl_setopt_array($curl, [CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode((object) $payload, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . ($this->csrf[$jar] ?? '')]]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        self::assertIsString($body, curl_error($curl));
        unset($curl);
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        if (is_string($decoded['csrf_token'] ?? null)) $this->csrf[$jar] = $decoded['csrf_token'];
        return [$status, $decoded];
    }
}
