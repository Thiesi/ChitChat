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
        $this->withServer(['OPERATOR_API_TOKEN' => ''], function (string $baseUrl): void {
            [$status, $body, $headers] = $this->request($baseUrl, self::PATH . '?provider=networkxxiii&subject=x', 'Bearer ' . self::TOKEN);
            self::assertSame([404, ''], [$status, $body]);
            self::assertArrayNotHasKey('set-cookie', $headers);
        });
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
            'RATE_LIMIT_OPERATOR_REPORT_COUNTS_MAX_ATTEMPTS' => '9',
            'RATE_LIMIT_OPERATOR_REPORT_COUNTS_WINDOW_SECONDS' => '600',
        ], function (string $baseUrl): void {
            $query = self::PATH . '?provider=networkxxiii&subject=sub-1';

            // 1: no header. 2: wrong token. 3: the right token in the query string only.
            foreach ([null, 'Bearer ' . self::TOKEN . 'x', null] as $index => $header) {
                $url = $index === 2 ? $query . '&token=' . self::TOKEN . '&access_token=' . self::TOKEN : $query;
                [$status, $body, $headers] = $this->request($baseUrl, $url, $header);
                self::assertSame(401, $status, (string) $index);
                self::assertSame('unauthorized', $body['error']['code'] ?? null);
                self::assertStringStartsWith('Bearer', $headers['www-authenticate'] ?? '');
                self::assertArrayNotHasKey('set-cookie', $headers);
            }

            // 4: the answer: counts only, not cached, no cookie.
            [$status, $body, $headers] = $this->request($baseUrl, $query, 'Bearer ' . self::TOKEN);
            self::assertSame(200, $status);
            self::assertSame(['subject_known' => true, 'distinct_reporters' => ['last_24_hours' => 1, 'last_7_days' => 1]], $body);
            self::assertSame('no-store', $headers['cache-control'] ?? null);
            self::assertArrayNotHasKey('set-cookie', $headers);

            // 5, 6: validation. 7: an unknown subject.
            [$status, $body] = $this->request($baseUrl, self::PATH . '?provider=elsewhere&subject=sub-1', 'Bearer ' . self::TOKEN);
            self::assertSame([400, 'validation_error'], [$status, $body['error']['code'] ?? null]);
            [$status, $body] = $this->request($baseUrl, self::PATH . '?provider=networkxxiii&subject=' . rawurlencode("a\nb"), 'Bearer ' . self::TOKEN);
            self::assertSame([400, 'validation_error'], [$status, $body['error']['code'] ?? null]);
            [$status, $body] = $this->request($baseUrl, self::PATH . '?provider=networkxxiii&subject=nobody', 'Bearer ' . self::TOKEN);
            self::assertSame([200, false], [$status, $body['subject_known'] ?? null]);

            // Only GET; answered before the rate limit, so it uses up no attempt.
            [$status, $body] = $this->request($baseUrl, $query, 'Bearer ' . self::TOKEN, 'POST');
            self::assertSame([405, 'method_not_allowed'], [$status, $body['error']['code'] ?? null]);

            // 8 and 9 are the last allowed attempts; the 10th is limited, even with the right token.
            self::assertSame(200, $this->request($baseUrl, $query, 'Bearer ' . self::TOKEN)[0]);
            self::assertSame(200, $this->request($baseUrl, $query, 'Bearer ' . self::TOKEN)[0]);
            [$status, $body] = $this->request($baseUrl, $query, 'Bearer ' . self::TOKEN);
            self::assertSame([429, 'rate_limited'], [$status, $body['error']['code'] ?? null]);
        });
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
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, null, [...getenv(), ...$environment]);
        self::assertIsResource($process);
        fclose($pipes[0]);
        try {
            PhpHttpFixture::waitUntilReady($process, $address, $log);
            $test('http://' . $address);
            self::assertSame([], array_values(array_diff(scandir($sessions) ?: [], ['.', '..'])), 'No session file is written.');
        } finally {
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
            }
            proc_close($process);
            TestScratch::remove($log);
            TestScratch::remove($sessions);
        }
    }

    /** @return array{int,mixed,array<string,string>} */
    private function request(string $baseUrl, string $path, ?string $authorization, string $method = 'GET'): array
    {
        $curl = curl_init($baseUrl . $path);
        self::assertNotFalse($curl);
        $headers = [];
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $authorization === null ? [] : ['Authorization: ' . $authorization],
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
