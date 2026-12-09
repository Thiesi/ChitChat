<?php

declare(strict_types=1);

namespace ChitChat\Tests\Integration;

use ChitChat\Tests\Support\PhpHttpFixture;
use ChitChat\Tests\Support\TestScratch;
use PHPUnit\Framework\TestCase;

/**
 * PHP's real garbage collection against the files handler, behind the real HTTP bootstrap (#488).
 * php.ini says 1440 s and collects on every request; ChitChat's 30 days must win.
 * No database: a POST to session.php is refused (405) after the session starts.
 */
final class SessionGarbageCollectionHttpTest extends TestCase
{
    private const DAY = 86_400;
    private const SESSION_NAME = 'CHITCHATSESSID';

    public function testOnlySessionsUnusedForTheIdlePeriodAreCollectedAndAnyRequestWithTheCookieCounts(): void
    {
        $sessions = TestScratch::directory('session-gc-http');
        $log = TestScratch::file('session-gc-http-log');
        $now = time();
        $hoursOld = $this->sessionFile($sessions, $now - 2 * 3_600);
        $nearlyIdle = $this->sessionFile($sessions, $now - 29 * self::DAY);
        $idle = $this->sessionFile($sessions, $now - 31 * self::DAY);
        $returning = $this->sessionFile($sessions, $now - 10 * self::DAY);

        $socket = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
        self::assertIsResource($socket, $message);
        $address = stream_socket_get_name($socket, false);
        self::assertIsString($address);
        fclose($socket);
        $process = proc_open([PHP_BINARY,
            '-d', 'session.save_path=' . $sessions,
            '-d', 'session.gc_maxlifetime=1440',
            '-d', 'session.gc_probability=1',
            '-d', 'session.gc_divisor=1',
            '-d', 'display_errors=0',
            '-S', $address, '-t', dirname(__DIR__, 2) . '/public'],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, null,
            // Explicit values win over any .env the child's bootstrap might load from this checkout.
            ['SESSION_IDLE_DAYS' => '30', 'SESSION_NAME' => self::SESSION_NAME] + getenv());
        self::assertIsResource($process);
        fclose($pipes[0]);
        try {
            PhpHttpFixture::waitUntilReady($process, $address, $log);
            // Without a cookie: a new session, and garbage collection runs at its start.
            [$status, $headers] = $this->post($address, null);
            self::assertSame(405, $status);
            self::assertMatchesRegularExpression('/^Set-Cookie: ' . self::SESSION_NAME . '=/mi', $headers);

            clearstatcache();
            self::assertFileExists($hoursOld, 'php.ini\'s 1440 s applied: a two-hour-old session was collected.');
            self::assertFileExists($nearlyIdle);
            self::assertFileDoesNotExist($idle, 'A session unused for 31 days survived.');

            // A request that sends the cookie back counts as use even when it is refused: with its data
            // unchanged, PHP's lazy write updates the file's timestamp.
            [$status] = $this->post($address, basename($returning));
            self::assertSame(405, $status);
            clearstatcache();
            self::assertFileExists($returning);
            self::assertGreaterThanOrEqual($now - 5, filemtime($returning), 'The returning session was not touched.');
        } finally {
            proc_terminate($process);
            proc_close($process);
            TestScratch::remove($sessions);
            TestScratch::remove($log);
        }
    }

    private function sessionFile(string $directory, int $modifiedAt): string
    {
        $path = $directory . DIRECTORY_SEPARATOR . 'sess_' . bin2hex(random_bytes(16));
        // Data as a real session holds it. PHP never re-touches an empty one: it writes zero bytes.
        self::assertNotFalse(file_put_contents($path, 'csrf_token|s:64:"' . bin2hex(random_bytes(32)) . '";'));
        self::assertTrue(touch($path, $modifiedAt));
        return $path;
    }

    /** @return array{int,string} */
    private function post(string $address, ?string $sessionFile): array
    {
        $cookie = $sessionFile === null ? ''
            : 'Cookie: ' . self::SESSION_NAME . '=' . substr($sessionFile, strlen('sess_')) . "\r\n";
        $context = stream_context_create(['http' => [
            'method' => 'POST', 'header' => $cookie . "Content-Type: application/json\r\n",
            'content' => '{}', 'ignore_errors' => true, 'timeout' => 10,
        ]]);
        $body = file_get_contents('http://' . $address . '/api/v1/session.php', false, $context);
        self::assertIsString($body);
        $headers = implode("\r\n", $http_response_header);
        self::assertSame(1, preg_match('/\AHTTP\/\S+ (\d{3})/', $headers, $match));
        return [(int) $match[1], $headers];
    }
}
