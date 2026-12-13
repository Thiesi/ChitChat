<?php

declare(strict_types=1);

namespace ChitChat\Tests\Integration;

use ChitChat\Auth\AuthService;
use ChitChat\Tests\Support\PhpHttpFixture;
use ChitChat\Tests\Support\TestScratch;

/** operator/report-counts.php over real HTTP (#497): absent without a token, header-only bearer, no session. */
final class OperatorReportCountsHttpTest extends DatabaseTestCase
{
    private const TOKEN = 'operator-token-for-tests-0123456789abcdef';
    private const PATH = '/api/v1/operator/report-counts.php';

    public function testTheEndpointDoesNotExistWithoutAToken(): void
    {
        // Unset, or only whitespace: off. Every method gets the same bare 404.
        foreach (['', "  \t "] as $token) {
            $this->withServer(['OPERATOR_API_TOKEN' => $token, 'OPERATOR_API_PROVIDER' => ''], function (string $baseUrl): void {
                foreach (['GET', 'POST'] as $method) {
                    [$status, $body, $headers] = $this->request($baseUrl, self::PATH . '?provider=networkxxiii&subject=x', 'Bearer ' . self::TOKEN, $method);
                    self::assertSame([404, ''], [$status, $body], $method);
                    self::assertArrayNotHasKey('set-cookie', $headers);
                }
            });
        }
    }

    public function testAnswersCountsOnlyForTheHeaderTokenAndStartsNoSession(): void
    {
        $auth = new AuthService($this->pdo, $this->config);
        $subject = $auth->register('Subject', 'a very secure password', '127.0.0.1');
        $reporter = $auth->register('Reporter', 'another secure password', '127.0.0.2');
        $this->pdo->prepare("INSERT INTO user_identities (user_id, provider, subject) VALUES (?, 'networkxxiii', 'sub-1')")
            ->execute([$subject->id]);
        $case = $this->pdo->prepare("INSERT INTO moderation_cases (subject_kind, scope_key, subject_user_id) VALUES ('user', 'global', ?) RETURNING id");
        $case->execute([$subject->id]);
        $this->pdo->prepare("INSERT INTO moderation_reports (case_id, reporter_user_id, category) VALUES (?, ?, 'spam')")
            ->execute([(int) $case->fetchColumn(), $reporter->id]);

        $this->withServer([
            'OPERATOR_API_TOKEN' => self::TOKEN,
            'RATE_LIMIT_OPERATOR_REPORT_COUNTS_MAX_ATTEMPTS' => '12',
            'RATE_LIMIT_OPERATOR_REPORT_COUNTS_WINDOW_SECONDS' => '600',
        ], function (string $baseUrl): void {
            $query = self::PATH . '?provider=networkxxiii&subject=sub-1';
            $bearer = 'Bearer ' . self::TOKEN;

            // 1: no header. 2: wrong token. 3: the right token in the query string only.
            // 4: a session cookie without a bearer token.
            foreach ([[null, $query], [$bearer . 'x', $query],
                [null, $query . '&token=' . self::TOKEN . '&access_token=' . self::TOKEN]] as $index => [$header, $url]) {
                $this->assertUnauthorized($this->request($baseUrl, $url, $header), (string) $index);
            }
            // A real signed-in session's cookie, replayed without a bearer token.
            $cookie = $this->signIn($baseUrl, 'Reporter', 'another secure password');
            [$status, $body] = $this->request($baseUrl, '/api/v1/session.php', null, 'GET', [$cookie]);
            self::assertSame([200, 'Reporter'], [$status, $body['user']['username'] ?? null], 'The cookie is a live session.');
            $this->assertUnauthorized($this->request($baseUrl, $query, null, 'GET', [$cookie]), 'cookie');

            // 5: the answer, with the scheme in any case: counts only, not cached, no cookie.
            [$status, $body, $headers] = $this->request($baseUrl, $query, 'bearer ' . self::TOKEN);
            self::assertSame(200, $status);
            self::assertSame(['subject_known' => true, 'distinct_reporters' => ['last_24_hours' => 1, 'last_7_days' => 1],
                'guest_reporters' => ['last_24_hours' => 0, 'last_7_days' => 0]], $body);
            self::assertSame('no-store', $headers['cache-control'] ?? null);
            self::assertArrayNotHasKey('set-cookie', $headers);

            // 6, 7: the token is bound to OPERATOR_API_PROVIDER. Any other provider, known (Google)
            // or not, gets the same bare 404 as an unconfigured endpoint.
            foreach (['google', 'elsewhere'] as $provider) {
                [$status, $body] = $this->request($baseUrl, self::PATH . '?provider=' . $provider . '&subject=sub-1', $bearer);
                self::assertSame([404, ''], [$status, $body], $provider);
            }
            // 8: a control character. 9: invalid UTF-8. 10: an unknown subject.
            foreach (['a%0Ab', '%FF%FE'] as $subject) {
                [$status, $body] = $this->request($baseUrl, self::PATH . '?provider=networkxxiii&subject=' . $subject, $bearer);
                self::assertSame([400, 'validation_error'], [$status, $body['error']['code'] ?? null], $subject);
            }
            [$status, $body] = $this->request($baseUrl, self::PATH . '?provider=networkxxiii&subject=nobody', $bearer);
            self::assertSame([200, false], [$status, $body['subject_known'] ?? null]);

            // Only GET; answered before the rate limit, so it uses up no attempt.
            [$status, $body] = $this->request($baseUrl, $query, $bearer, 'POST');
            self::assertSame([405, 'method_not_allowed'], [$status, $body['error']['code'] ?? null]);

            // 11 and 12 are the last allowed attempts; the 13th is limited, even with the right token.
            self::assertSame(200, $this->request($baseUrl, $query, $bearer)[0]);
            self::assertSame(200, $this->request($baseUrl, $query, $bearer)[0]);
            [$status, $body] = $this->request($baseUrl, $query, $bearer);
            self::assertSame([429, 'rate_limited'], [$status, $body['error']['code'] ?? null]);
        });
    }

    /** Signs in through login.php and returns the session cookie as a request header. */
    private function signIn(string $baseUrl, string $username, string $password): string
    {
        $jar = TestScratch::file('operator-report-counts-http-cookies');
        $send = function (string $path, ?string $payload, array $headers) use ($baseUrl, $jar): array {
            $curl = curl_init($baseUrl . $path);
            self::assertNotFalse($curl);
            curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
                CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar, CURLOPT_HTTPHEADER => $headers]);
            if ($payload !== null) {
                curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload]);
            }
            $body = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            self::assertIsString($body, curl_error($curl));
            unset($curl); // Writes the cookie jar.

            return [$status, json_decode($body, true, 512, JSON_THROW_ON_ERROR)];
        };
        try {
            [, $session] = $send('/api/v1/session.php', null, []);
            self::assertIsString($session['csrf_token'] ?? null);
            [$status] = $send('/api/v1/login.php', json_encode(['username' => $username, 'password' => $password], JSON_THROW_ON_ERROR),
                ['Content-Type: application/json', 'X-CSRF-Token: ' . $session['csrf_token']]);
            self::assertSame(200, $status);
            $cookies = (string) file_get_contents($jar);
        } finally {
            TestScratch::remove($jar);
        }
        $matched = preg_match('/\tCHITCHATSESSID\t(\S+)\s*$/m', $cookies, $match);
        self::assertSame(1, $matched, 'login.php set the session cookie.');

        return 'Cookie: CHITCHATSESSID=' . $match[1];
    }

    /** @param array{int,mixed,array<string,string>} $response */
    private function assertUnauthorized(array $response, string $case): void
    {
        [$status, $body, $headers] = $response;
        self::assertSame(401, $status, $case);
        self::assertIsArray($body, $case);
        self::assertSame('unauthorized', $body['error']['code'] ?? null, $case);
        self::assertStringStartsWith('Bearer', $headers['www-authenticate'] ?? '', $case);
        self::assertArrayNotHasKey('set-cookie', $headers, $case);
    }

    /** @param array<string,string> $environment @param callable(string):void $test */
    private function withServer(array $environment, callable $test): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertIsResource($socket, $errorMessage);
        $address = stream_socket_get_name($socket, false);
        self::assertIsString($address);
        fclose($socket);
        $log = TestScratch::file('operator-report-counts-http-log');
        $sessions = TestScratch::directory('operator-report-counts-http-sessions');
        $process = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $sessions, '-S', $address, '-t', dirname(__DIR__, 2) . '/public'],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, null, [...getenv(), 'NETWORKXXIII_OIDC_CLIENT_ID' => 'operator-test-client',
                'NETWORKXXIII_OIDC_CLIENT_SECRET' => 'operator-test-secret', 'OPERATOR_API_PROVIDER' => 'networkxxiii', ...$environment]);
        self::assertIsResource($process);
        fclose($pipes[0]);
        try {
            PhpHttpFixture::waitUntilReady($process, $address, $log);
            $test('http://' . $address);
            // The operator requests write no session file: at most the one test sign-in's.
            self::assertLessThanOrEqual(1, count(array_diff(scandir($sessions) ?: [], ['.', '..'])), 'No session file is written.');
        } finally {
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
            }
            proc_close($process);
            TestScratch::remove($log);
            TestScratch::remove($sessions);
        }
    }

    /**
     * @param list<string> $extraHeaders
     * @return array{int,mixed,array<string,string>}
     */
    private function request(string $baseUrl, string $path, ?string $authorization, string $method = 'GET', array $extraHeaders = []): array
    {
        $curl = curl_init($baseUrl . $path);
        self::assertNotFalse($curl);
        $headers = [];
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => [...($authorization === null ? [] : ['Authorization: ' . $authorization]), ...$extraHeaders],
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
                $separator = strpos($line, ':');
                if ($separator !== false) {
                    $headers[strtolower(trim(substr($line, 0, $separator)))] = trim(substr($line, $separator + 1));
                }
                return strlen($line);
            }]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        self::assertIsString($body, curl_error($curl));
        unset($curl);
        if (str_starts_with($headers['content-type'] ?? '', 'application/json')) {
            return [$status, json_decode($body, true, 512, JSON_THROW_ON_ERROR), $headers];
        }

        return [$status, $body, $headers];
    }
}
