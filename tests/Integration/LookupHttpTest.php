<?php

declare(strict_types=1);

namespace ChitChat\Tests\Integration;

use ChitChat\Auth\AuthService;
use ChitChat\Room\RoomService;
use ChitChat\Tests\Support\PhpHttpFixture;
use ChitChat\Tests\Support\TestScratch;

/**
 * #514: the five lookups that carry what someone typed answer a POST with a JSON body exactly
 * as they answer a GET with query parameters, so a client can keep the typed text out of the
 * request address. Over real HTTP, because the point is where the parameters travel.
 */
final class LookupHttpTest extends DatabaseTestCase
{
    private string $baseUrl;
    /** @var array<string,string> */
    private array $cookies = [];
    /** @var array<string,string> */
    private array $csrf = [];
    /** @var array<string,string> */
    private array $headers = [];

    public function testEveryLookupAnswersAPostBodyLikeItsQueryString(): void
    {
        $auth = new AuthService($this->pdo, $this->config);
        $root = $auth->register('Root', 'a very secure password', '127.0.0.1');
        $mod = $auth->register('AnnMod', 'a very secure password', '127.0.0.2');
        $subject = $auth->register('AnnSubject', 'a very secure password', '127.0.0.3');
        $outsider = $auth->register('Bea', 'a very secure password', '127.0.0.4');
        $rooms = new RoomService($this->pdo);
        $room = $rooms->create($root, 'lookup-room', 'Lookup room', '', 'public', 0, 0, '127.0.0.1');
        $rooms->join($mod, $room->id, '127.0.0.2');
        $rooms->join($subject, $room->id, '127.0.0.3');

        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertIsResource($socket, $errorMessage);
        $address = stream_socket_get_name($socket, false);
        self::assertIsString($address);
        fclose($socket);
        $this->baseUrl = 'http://' . $address;
        $log = TestScratch::file('lookup-http-log');
        $sessions = TestScratch::directory('lookup-http-sessions');
        $process = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $sessions,
            '-S', $address, '-t', dirname(__DIR__, 2) . '/public'],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        try {
            PhpHttpFixture::waitUntilReady($process, $address, $log);

            // A client learns from the session that it may use the POST form.
            [$status, $session] = $this->send('anonymous', 'GET', '/api/v1/session.php');
            self::assertSame(200, $status);
            self::assertTrue($session['capabilities']['lookups_by_post']);

            foreach (['root' => 'Root', 'member' => 'AnnSubject'] as $client => $name) {
                $this->send($client, 'GET', '/api/v1/session.php');
                self::assertSame(200, $this->send($client, 'POST', '/api/v1/login.php',
                    ['username' => $name, 'password' => 'a very secure password'])[0]);
            }

            // [client, endpoint, parameters, the ids it finds, its rate-limit policy]
            $lookups = [
                'people search' => ['member', 'direct-messages/users.php',
                    ['search' => 'ann', 'limit' => 10], [$mod->id], 'direct_message_user_search'],
                'mention completion' => ['member', 'rooms/mentionable-users.php',
                    ['room_id' => $room->id, 'search' => 'ann', 'limit' => 8], [$mod->id], 'room_mentionable_user_search'],
                'user directory' => ['root', 'admin/users.php',
                    ['search' => 'Ann', 'limit' => 50, 'sort' => 'id'], [$mod->id, $subject->id], 'admin_user_search'],
                'who can be invited' => ['root', 'admin/rooms/search-users.php',
                    ['room_id' => $room->id, 'search' => 'be', 'limit' => 20], [$outsider->id], 'room_invitable_user_search'],
                'direct-message inspection' => ['root', 'admin/direct-messages/users.php',
                    ['search' => 'ann', 'limit' => 20], [$mod->id, $subject->id], 'admin_direct_message_user_search'],
            ];
            $actors = ['root' => $root->id, 'member' => $subject->id];
            $auditRows = fn (): int => (int) $this->pdo->query('SELECT count(*) FROM audit_log')->fetchColumn();
            $auditedBefore = $auditRows();

            foreach ($lookups as $name => [$client, $endpoint, $parameters, $expectedIds, $policy]) {
                $path = '/api/v1/' . $endpoint;

                // The GET form that installed clients use keeps working.
                [$status, $byQuery] = $this->send($client, 'GET', $path . '?' . http_build_query($parameters));
                self::assertSame(200, $status, $name);
                self::assertSame($expectedIds, array_column($byQuery['users'], 'id'), $name);

                // The POST form gives the same answer, with nothing in the address.
                [$status, $byBody] = $this->send($client, 'POST', $path, $parameters);
                self::assertSame(200, $status, $name);
                self::assertSame($byQuery, $byBody, $name);

                // A POST reads only its body: the same parameters in its address find nothing to
                // work with, so the form can't be half-adopted by accident.
                [$status, $ignored] = $this->send($client, 'POST', $path . '?' . http_build_query($parameters), []);
                if ($endpoint === 'admin/users.php') {
                    // The directory needs no parameter: it lists everyone, unfiltered.
                    self::assertSame(200, $status, $name);
                    self::assertSame([$root->id, $mod->id, $subject->id, $outsider->id], array_column($ignored['users'], 'id'), $name);
                } else {
                    self::assertSame(400, $status, $name);
                    self::assertSame('validation_error', $ignored['error']['code'], $name);
                }

                // Like every POST it needs the session's CSRF token.
                [$status, $refused] = $this->send($client, 'POST', $path, $parameters, false);
                self::assertSame(403, $status, $name);
                self::assertSame('csrf_failed', $refused['error']['code'], $name);

                // The body is typed JSON: a number is not a search term.
                [$status, $mistyped] = $this->send($client, 'POST', $path, ['search' => 5] + $parameters);
                self::assertSame(400, $status, $name);
                self::assertSame('validation_error', $mistyped['error']['code'], $name);

                // Any other method is refused, and the answer names both forms.
                [$status, $other] = $this->send($client, 'PUT', $path, $parameters);
                self::assertSame(405, $status, $name);
                self::assertSame('method_not_allowed', $other['error']['code'], $name);
                self::assertSame('GET, POST', $this->headers['allow'] ?? null, $name);

                // Both forms draw on the same rate limit: the GET, and the three POSTs that got
                // past the CSRF check. The refused POST and the PUT never reach it.
                $count = $this->pdo->prepare('SELECT attempt_count FROM request_rate_limits WHERE scope = :scope AND identifier_hash = :hash');
                $count->execute(['scope' => $policy, 'hash' => hash('sha256', 'user:' . $actors[$client])]);
                self::assertSame(4, (int) $count->fetchColumn(), $name);

                // Signed out, both forms answer 401, which sends a page to sign-in: a POST with the
                // visitor's own CSRF token, and one without any, because the sign-in check comes first.
                self::assertSame(401, $this->send('anonymous', 'GET', $path . '?' . http_build_query($parameters))[0], $name);
                self::assertSame(401, $this->send('anonymous', 'POST', $path, $parameters)[0], $name);
                self::assertSame(401, $this->send('anonymous', 'POST', $path, $parameters, false)[0], $name);
            }

            // No lookup leaves a trace in the audit trail, in either form.
            self::assertSame($auditedBefore, $auditRows());

            // A member can't reach the administration lookups by changing the method.
            foreach (['user directory', 'who can be invited', 'direct-message inspection'] as $name) {
                [, $endpoint, $parameters] = $lookups[$name];
                [$status, $denied] = $this->send('member', 'POST', '/api/v1/' . $endpoint, $parameters);
                self::assertSame(403, $status, $name);
                self::assertSame('forbidden', $denied['error']['code'], $name);
            }

            // The directory pages through a POST body as it does through the address: by its
            // cursor, which encodes the search it belongs to, and by the older after_id.
            $directory = '/api/v1/admin/users.php';
            [$status, $first] = $this->send('root', 'POST', $directory, ['search' => 'Ann', 'limit' => 1]);
            self::assertSame(200, $status);
            self::assertSame([$mod->id], array_column($first['users'], 'id'));
            self::assertIsString($first['next_cursor']);
            [$status, $next] = $this->send('root', 'POST', $directory, ['search' => 'Ann', 'limit' => 1, 'cursor' => $first['next_cursor']]);
            self::assertSame(200, $status);
            self::assertSame([$subject->id], array_column($next['users'], 'id'));
            self::assertNull($next['next_cursor']);
            [$status, $after] = $this->send('root', 'POST', $directory, ['after_id' => $subject->id]);
            self::assertSame(200, $status);
            self::assertSame([$outsider->id], array_column($after['users'], 'id'));

            // A body that isn't a JSON object is refused as such, in every lookup.
            foreach ($lookups as $name => [$client, $endpoint]) {
                foreach (['{"search": "an', '["ann"]', '"ann"'] as $raw) {
                    [$status, $invalid] = $this->send($client, 'POST', '/api/v1/' . $endpoint, null, true, $raw);
                    self::assertSame(400, $status, $name . ' ' . $raw);
                    self::assertSame('invalid_json', $invalid['error']['code'], $name . ' ' . $raw);
                }
            }
        } finally {
            if (proc_get_status($process)['running']) proc_terminate($process);
            proc_close($process);
            TestScratch::remove($log);
            TestScratch::remove($sessions);
            foreach ($this->cookies as $cookie) TestScratch::remove($cookie);
        }
    }

    /**
     * @param ?array<string,mixed> $payload sent as a JSON object; null sends no body
     * @param ?string $raw a body sent as it is, in place of $payload
     * @return array{int,array<string,mixed>}
     */
    private function send(string $client, string $method, string $path, ?array $payload = null, bool $withCsrf = true, ?string $raw = null): array
    {
        $cookie = $this->cookies[$client] ??= TestScratch::file('lookup-cookie-' . $client);
        $curl = curl_init($this->baseUrl . $path);
        self::assertNotFalse($curl);
        $this->headers = [];
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $cookie,
            CURLOPT_COOKIEJAR => $cookie, CURLOPT_TIMEOUT => 10, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HEADERFUNCTION => function ($handle, string $line): int {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $this->headers[strtolower(trim($name))] = trim($value);
                }
                return strlen($line);
            }]);
        if ($payload !== null || $raw !== null) {
            curl_setopt_array($curl, [
                CURLOPT_POSTFIELDS => $raw ?? json_encode((object) $payload, JSON_THROW_ON_ERROR),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . ($withCsrf ? ($this->csrf[$client] ?? '') : '')]]);
        }
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        self::assertIsString($body, curl_error($curl));
        unset($curl);
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertStringContainsString('no-store', $this->headers['cache-control'] ?? '');
        if (isset($decoded['csrf_token']) && is_string($decoded['csrf_token'])) {
            $this->csrf[$client] = $decoded['csrf_token'];
        }
        return [$status, $decoded];
    }
}
