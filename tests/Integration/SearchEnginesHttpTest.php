<?php

declare(strict_types=1);

namespace ChitChat\Tests\Integration;

use ChitChat\Auth\AuthService;
use ChitChat\Tests\Support\PhpHttpFixture;
use ChitChat\Tests\Support\TestScratch;

/**
 * robots.txt, sitemap.xml and X-Robots-Tag over real HTTP, in each search-engine mode (#504),
 * through a router that models Apache FallbackResource and nginx try_files.
 */
final class SearchEnginesHttpTest extends DatabaseTestCase
{
    private string $baseUrl = '';

    public function testEachModeAnswersRobotsSitemapAndMarksEverythingButThePublicPages(): void
    {
        (new AuthService($this->pdo, $this->config))->register('Root', 'a very secure password', '127.0.0.1');
        // Privacy hosted, rules external, terms and legal notice missing.
        $this->pdo->exec("UPDATE policy_documents SET source = 'hosted', markdown = '# Privacy', version = 1, updated_at = '2026-12-01T10:00:00Z' WHERE document = 'privacy'");
        $this->pdo->exec("UPDATE policy_documents SET source = 'external', url = 'https://elsewhere.example/rules', version = 1, updated_at = NOW() WHERE document = 'rules'");

        $address = $this->address();
        $this->baseUrl = 'http://' . $address;
        $log = TestScratch::file('search-engines-http-log');
        $sessions = TestScratch::directory('search-engines-http-sessions');
        // Mixed case, the default port and a trailing slash, as an operator may write it: every
        // address below is built from Config's normalised origin, https://chat.test.
        // APP_DEBUG off as in production (CI sets it on): debug shows PHP's own error output, not
        // ChitChat's error page, and the 500 check below is about that page.
        $environment = array_merge(getenv(), ['APP_ENV' => 'test', 'APP_DEBUG' => '0', 'APP_ORIGIN' => 'HTTPS://Chat.TEST:443/', 'SESSION_COOKIE_SECURE' => '0']);
        unset($environment['PHP_CLI_SERVER_WORKERS']);
        $process = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $sessions, '-S', $address, '-t', dirname(__DIR__, 2) . '/public',
            dirname(__DIR__) . '/Support/fallback-http-router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, null, $environment);
        self::assertIsResource($process);
        fclose($pipes[0]);
        try {
            PhpHttpFixture::waitUntilReady($process, $address, $log);

            // Not chosen (an existing installation): the public pages as before #504, everything else marked.
            self::assertSame(404, $this->get('/robots.txt')['status']);
            self::assertSame(404, $this->get('/sitemap.xml')['status']);
            $this->assertIndexable('/', true);
            $this->assertIndexable('/privacy.php', true);
            $this->assertMarked();
            $front = $this->get('/')['body'];
            self::assertStringContainsString('<link rel="canonical" href="https://chat.test/">', $front);
            self::assertStringContainsString('<meta name="description" content="ChitChat self-hosted browser chat">', $front);
            $privacy = $this->get('/privacy.php')['body'];
            self::assertStringContainsString('<link rel="canonical" href="https://chat.test/privacy.php">', $privacy);
            self::assertStringContainsString('<meta name="description" content="Privacy policy for ChitChat.">', $privacy);
            self::assertStringContainsString('<link rel="canonical" href="https://chat.test/privacy.php">', $this->get('/privacy.php?embedded=1')['body']);

            // Kept out: every ChitChat page may be crawled and says noindex; the host's own pages are disallowed.
            $this->pdo->exec("UPDATE system_settings SET search_engines = 'keep_out', search_engine_extra_paths = '{/app/privacy}' WHERE id = 1");
            $robots = $this->get('/robots.txt');
            self::assertSame([200, 'text/plain; charset=utf-8', "User-agent: *\nDisallow: /app/privacy$\n"],
                [$robots['status'], $robots['headers']['content-type'][0] ?? null, $robots['body']]);
            self::assertSame(404, $this->get('/sitemap.xml')['status']);
            $this->assertIndexable('/', false);
            $this->assertIndexable('/privacy.php', false);
            $this->assertMarked();

            // Indexed: the allow-list, the sitemap, and only the public pages unmarked.
            $this->pdo->exec("UPDATE system_settings SET search_engines = 'index', sign_in_description = 'Talk with friends & neighbours.', sign_in_description_lang = 'en' WHERE id = 1");
            $robots = $this->get('/robots.txt')['body'];
            self::assertStringContainsString("Disallow: /\nAllow: /$\nAllow: /privacy.php$\nAllow: /app/privacy$\n", $robots);
            self::assertStringNotContainsString('/rules.php', $robots, 'An external document is the administrator\'s page, not ours.');
            self::assertStringEndsWith("Sitemap: https://chat.test/sitemap.xml\n", $robots);
            $sitemap = $this->get('/sitemap.xml');
            self::assertSame([200, 'application/xml; charset=utf-8'], [$sitemap['status'], $sitemap['headers']['content-type'][0] ?? null]);
            self::assertSame(
                "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n"
                . "  <url><loc>https://chat.test/</loc></url>\n"
                . "  <url><loc>https://chat.test/privacy.php</loc><lastmod>2026-12-01T10:00:00+00:00</lastmod></url>\n"
                . "  <url><loc>https://chat.test/app/privacy</loc></url>\n</urlset>\n",
                $sitemap['body'],
            );
            $this->assertIndexable('/', true);
            $this->assertIndexable('/privacy.php', true);
            $this->assertMarked();
            // HEAD answers like GET.
            self::assertSame([200, []], [$this->get('/', 'HEAD')['status'], $this->get('/', 'HEAD')['headers']['x-robots-tag'] ?? []]);
            self::assertSame(['noindex'], $this->get('/account.php', 'HEAD')['headers']['x-robots-tag'] ?? []);
            // A page that fails after taking its noindex off gets it back with the status page. (A
            // request that doesn't ask for HTML gets PHP's bare 500; search engines index no 5xx.)
            $failure = $this->get('/__search-engines-failure');
            self::assertSame([500, ['noindex']], [$failure['status'], $failure['headers']['x-robots-tag'] ?? []]);
            // robots.txt without the documents would be cached for a day: a failed read is a 503.
            $this->pdo->exec('ALTER TABLE policy_documents RENAME TO policy_documents_hidden');
            try {
                $unavailable = $this->get('/robots.txt');
                self::assertSame([503, ['300']], [$unavailable['status'], $unavailable['headers']['retry-after'] ?? []]);
                self::assertSame(503, $this->get('/sitemap.xml')['status']);
            } finally {
                $this->pdo->exec('ALTER TABLE policy_documents_hidden RENAME TO policy_documents');
            }
            self::assertSame(200, $this->get('/robots.txt')['status']);
            self::assertStringContainsString('<meta name="description" content="Talk with friends &amp; neighbours.">', $this->get('/')['body']);
        } finally {
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
            }
            proc_close($process);
            TestScratch::remove($log);
            TestScratch::remove($sessions);
        }
    }

    /** The responses that are never indexable carry X-Robots-Tag: noindex in every mode. */
    private function assertMarked(): void
    {
        // Every variant of a public page's address stays marked: only the one address is indexable.
        $marked = [
            '/?x' => 200,
            '/?mfa=continue' => 200,
            '//' => 200,
            '/index.php' => 200,
            '/privacy.php?utm_source=x' => 200,
            '/privacy.php/x' => null,
            '/privacy.php?embedded=1' => 200,
            '/rules.php' => 302,
            '/terms.php' => 404,
            '/nothing-here' => 404,
            '/api/v1/session.php' => 200,
            '/api/v1/admin/settings/get.php' => 401,
            '/account.php' => null,
            '/messages.php' => null,
            '/admin-settings.php' => null,
            '/manifest.php' => 200,
        ];
        foreach ($marked as $path => $status) {
            $response = $this->get($path);
            if ($status !== null) {
                self::assertSame($status, $response['status'], $path);
            }
            self::assertSame(['noindex'], $response['headers']['x-robots-tag'] ?? [], $path . ' must say noindex.');
        }
    }

    private function assertIndexable(string $path, bool $indexable): void
    {
        $response = $this->get($path);
        self::assertSame(200, $response['status'], $path);
        self::assertSame($indexable ? [] : ['noindex'], $response['headers']['x-robots-tag'] ?? [], $path);
    }

    /** @return array{status: int, headers: array<string, list<string>>, body: string} */
    private function get(string $path, string $method = 'GET'): array
    {
        // What a crawler sends: an HTML page is what it asks for (and what gets ChitChat's error page).
        $context = stream_context_create(['http' => ['method' => $method, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20,
            'header' => "Accept: text/html,application/xhtml+xml,*/*;q=0.8\r\n"]]);
        $body = file_get_contents($this->baseUrl . $path, false, $context);
        $lines = $http_response_header;
        self::assertMatchesRegularExpression('#^HTTP/\S+ (\d{3})#', $lines[0]);
        preg_match('#^HTTP/\S+ (\d{3})#', $lines[0], $match);
        $headers = [];
        foreach (array_slice($lines, 1) as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $headers[strtolower(trim($name))][] = trim($value);
        }

        return ['status' => (int) $match[1], 'headers' => $headers, 'body' => $body === false ? '' : $body];
    }

    private function address(): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertIsResource($socket, $errorMessage);
        $address = stream_socket_get_name($socket, false);
        self::assertIsString($address);
        fclose($socket);

        return $address;
    }
}
