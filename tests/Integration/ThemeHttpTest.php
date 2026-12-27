<?php

declare(strict_types=1);

namespace ChitChat\Tests\Integration;

use ChitChat\Auth\AuthService;
use ChitChat\Tests\Support\HarbourTheme;
use ChitChat\Tests\Support\PhpHttpFixture;
use ChitChat\Tests\Support\TemporaryPaths;
use ChitChat\Theme\Package\ThemePackageValidator;
use ChitChat\Theme\Storage\ThemeStylesheet;
use CURLFile;

/**
 * The installation theme over real HTTP (#462 PR 4): the four public endpoints and their
 * hardening, the admin API behind role, CSRF and step-up, the stylesheet link on pages, and the
 * refusal list as JSON data.
 */
final class ThemeHttpTest extends DatabaseTestCase
{
    use TemporaryPaths;

    private const STALE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private string $baseUrl;
    /** @var array<string, string> */
    private array $cookies = [];
    /** @var array<string, string> */
    private array $csrf = [];

    protected function tearDown(): void
    {
        $this->removeTemporaryPaths();
        parent::tearDown();
    }

    public function testTheThemeOverHttp(): void
    {
        if (!ThemePackageValidator::available()) {
            self::markTestSkipped('Theme packages need the zip and intl extensions and GD with PNG and WebP.');
        }
        $auth = new AuthService($this->pdo, $this->config);
        $auth->register('Root', 'a very secure password', '127.0.0.1');
        $auth->register('Member', 'another secure password', '127.0.0.2');
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertIsResource($socket, $errorMessage);
        $address = stream_socket_get_name($socket, false);
        self::assertIsString($address);
        fclose($socket);
        $this->baseUrl = 'http://' . $address;
        $log = $this->temporaryFile();
        $sessions = $this->temporaryDirectory(true);
        $ini = [];
        foreach (['zip', 'intl'] as $extension) {
            if (!extension_loaded($extension)) {
                $ini = [...$ini, '-d', 'extension=' . $extension];
            }
        }
        $process = proc_open([PHP_BINARY, ...$ini, '-d', 'session.save_path=' . $sessions, '-d', 'display_errors=0',
            '-S', $address, '-t', dirname(__DIR__, 2) . '/public'],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $admin = '/api/v1/admin/settings/theme/';
        try {
            PhpHttpFixture::waitUntilReady($process, $address, $log);

            // No theme: nothing is served and pages carry no link.
            self::assertSame(404, $this->request('public', '/installation-theme-css.php?revision=' . self::STALE . '&v=' . ThemeStylesheet::VERSION)['status']);
            $page = $this->request('public', '/');
            self::assertSame(200, $page['status']);
            self::assertStringNotContainsString('installation-theme', $page['body']);

            $this->login('root', 'Root', 'a very secure password');
            $this->login('member', 'Member', 'another secure password');
            $upload = fn (string $client, string $zip): array => $this->request($client, $admin . 'upload.php',
                ['package' => new CURLFile($this->temporaryFile($zip), 'application/zip', 'harbour.zip')], [], true);

            // Role, CSRF and step-up come before anything is read.
            self::assertSame(403, $upload('member', HarbourTheme::zip())['status']);
            self::assertSame(403, $this->request('member', $admin . 'get.php')['status']);
            self::assertSame(403, $this->request('member', $admin . 'download.php')['status']);
            $noProof = $upload('root', HarbourTheme::zip());
            self::assertSame('step_up_required', $this->json($noProof)['error']['code']);
            self::assertSame(403, $this->request('root', $admin . 'upload.php', ['package' => 'x'], ['X-CSRF-Token' => 'wrong'], true)['status']);
            self::assertSame(200, $this->request('root', '/api/v1/step-up.php', ['password' => 'a very secure password'])['status']);

            // A refusal lists every problem as JSON data; an entry name with markup is only ever a JSON string.
            $files = HarbourTheme::files();
            $files['fonts/<img src=x onerror=alert(1)>.woff2'] = HarbourTheme::woff2();
            $refused = $upload('root', HarbourTheme::zip(HarbourTheme::manifest(), $files));
            self::assertSame(422, $refused['status'], $refused['body']);
            self::assertStringStartsWith('application/json', $refused['headers']['content-type']);
            self::assertSame('nosniff', $refused['headers']['x-content-type-options']);
            $error = $this->json($refused)['error'];
            self::assertSame('theme_package_refused', $error['code']);
            self::assertIsArray($error['problems']);
            $keys = array_column($error['problems'], 'key');
            self::assertContains('archive: fonts/<img src=x onerror=alert(1)>.woff2', $keys);

            // The upload.
            $stored = $upload('root', HarbourTheme::zip());
            self::assertSame(200, $stored['status'], $stored['body']);
            $theme = $this->json($stored)['installation_theme'];
            self::assertIsArray($theme);
            $revision = $theme['revision'];
            self::assertIsString($revision);
            self::assertSame('Harbour', $this->json($this->request('root', $admin . 'get.php'))['installation_theme']['name']);

            // The four endpoints.
            $cssUrl = '/installation-theme-css.php?revision=' . $revision . '&v=' . ThemeStylesheet::VERSION;
            $css = $this->request('public', $cssUrl);
            self::assertSame(200, $css['status']);
            self::assertSame('text/css; charset=utf-8', $css['headers']['content-type']);
            self::assertStringContainsString('--ground: #0b0d10;', $css['body']);
            $font = $this->request('public', '/installation-theme-font.php?revision=' . $revision . '&file=1');
            self::assertSame('font/woff2', $font['headers']['content-type']);
            self::assertSame('wOF2', substr($font['body'], 0, 4));
            $licence = $this->request('public', '/installation-theme-license.php?revision=' . $revision . '&license=3');
            self::assertSame('text/plain; charset=utf-8', $licence['headers']['content-type']);
            self::assertSame("Fictional licence for the Harbour test fonts.\n", $licence['body']);
            $mark = $this->request('public', '/installation-theme-mark.php?revision=' . $revision);
            self::assertSame('image/png', $mark['headers']['content-type']);
            self::assertSame("\x89PNG", substr($mark['body'], 0, 4));
            foreach ([$css, $font, $licence, $mark] as $response) {
                self::assertSame(200, $response['status']);
                self::assertSame('nosniff', $response['headers']['x-content-type-options']);
                self::assertSame("default-src 'none'; sandbox", $response['headers']['content-security-policy']);
                self::assertSame('same-origin', $response['headers']['cross-origin-resource-policy']);
                self::assertSame('public, max-age=31536000, immutable', $response['headers']['cache-control']);
                self::assertArrayNotHasKey('set-cookie', $response['headers']);
                self::assertSame(304, $this->request('public', $cssUrl, null, ['If-None-Match' => $css['headers']['etag']])['status']);
            }
            $head = $this->request('public', '/installation-theme-font.php?revision=' . $revision . '&file=1', null, ['X-Test-Head' => '1']);
            self::assertSame('', $head['body']);
            self::assertSame(strlen($font['body']), (int) $head['headers']['content-length']);
            foreach (['/installation-theme-font.php?revision=' . $revision . '&file=7', '/installation-theme-font.php?revision=' . $revision . '&file=01',
                '/installation-theme-font.php?revision=' . $revision, '/installation-theme-license.php?revision=' . $revision . '&license=4',
                '/installation-theme-license.php?revision=' . $revision . '&font=3',
                '/installation-theme-css.php?revision=' . strtoupper($revision) . '&v=' . ThemeStylesheet::VERSION,
                '/installation-theme-css.php?revision=' . $revision . '%0A&v=' . ThemeStylesheet::VERSION,
                '/installation-theme-css.php?revision=' . self::STALE . '&v=' . ThemeStylesheet::VERSION, '/installation-theme-mark.php',
                // Another generator version's stylesheet is stale too.
                '/installation-theme-css.php?revision=' . $revision, '/installation-theme-css.php?revision=' . $revision . '&v=0', '/installation-theme-css.php?revision=' . $revision . '&v=1',
                '/installation-theme-css.php?revision=' . $revision . '&v=' . (ThemeStylesheet::VERSION + 1)] as $missing) {
                $response = $this->request('public', $missing);
                self::assertSame(404, $response['status'], $missing);
                self::assertSame('no-store', $response['headers']['cache-control'], $missing);
            }
            self::assertSame(405, $this->request('public', $cssUrl, ['x' => 1])['status']);

            // Pages: the stylesheet right after tokens.css, the switches and the dark-only mode.
            $page = $this->request('public', '/');
            self::assertMatchesRegularExpression('#<link rel="stylesheet" href="/assets/css/tokens\.css">\R  <link rel="stylesheet" href="/installation-theme-css\.php\?revision=' . $revision . '&amp;v=' . ThemeStylesheet::VERSION . '">#', $page['body']);
            self::assertStringContainsString(' data-theme-modes="dark"', $page['body']);
            self::assertStringContainsString('data-presence-style="lamp"', $page['body']);
            self::assertStringContainsString('/installation-theme-mark.php?revision=' . $revision, $page['body']);
            self::assertSame('no-store', $page['headers']['cache-control']);
            self::assertStringContainsString("/installation-theme-css.php?revision={$revision}&amp;v=", $this->request('public', '/privacy.php')['body']);
            // Appearance: the theme in Lantern's place, and the dark-only note (#462 PR 5).
            $account = $this->request('root', '/account.php')['body'];
            self::assertStringContainsString('<span class="scheme-name">Harbour</span>', $account);
            self::assertStringNotContainsString('<span class="scheme-name">Lantern</span>', $account);
            self::assertStringContainsString('data-theme-only-mode>Harbour is dark only.</p>', $account);
            self::assertStringContainsString('<p>Every built-in scheme has a light and a dark variant.', $account);

            // The download: the live package, for Super-Administrators only.
            $download = $this->request('root', $admin . 'download.php');
            self::assertSame(200, $download['status']);
            self::assertSame('application/zip', $download['headers']['content-type']);
            self::assertMatchesRegularExpression('/^attachment; filename="installation-theme-[0-9a-f]{12}\.zip"\z/', $download['headers']['content-disposition']);
            self::assertSame('nosniff', $download['headers']['x-content-type-options']);
            self::assertSame('no-store', $download['headers']['cache-control']);
            self::assertSame('Harbour', ThemePackageValidator::validate($download['body'])->name);

            // A frame for the bar. The theme above has none, so its pages and stylesheet carry none.
            // Replaced by one with a frame, the bar gets its two wrappers, the stylesheet the
            // frame's values, and the download keeps it.
            self::assertStringNotContainsString('data-frame', $page['body']);
            self::assertStringNotContainsString('--parent-', $css['body']);
            $framedManifest = HarbourTheme::manifest();
            $framedManifest['header']['frame'] = HarbourTheme::FRAME;
            $framed = $upload('root', HarbourTheme::zip($framedManifest));
            self::assertSame(200, $framed['status'], $framed['body']);
            $framedRevision = $this->json($framed)['installation_theme']['revision'];
            self::assertIsString($framedRevision);
            self::assertNotSame($revision, $framedRevision);
            $framedCssUrl = '/installation-theme-css.php?revision=' . $framedRevision . '&v=' . ThemeStylesheet::VERSION;
            $framedCss = $this->request('public', $framedCssUrl);
            self::assertSame(200, $framedCss['status']);
            self::assertSame(404, $this->request('public', $cssUrl)['status'], 'The replaced revision is gone.');
            self::assertStringContainsString(":root {\n  --parent-frame-width: 1120px;\n  --parent-frame-padding: 24px;\n  --parent-mark-top: 12px;\n}\n"
                . "@media (max-width: 600px) {\n  :root { --parent-mark-height: 40px; }\n}\n", $framedCss['body']);
            self::assertStringContainsString('<header class="parent-bar" data-place="auth" data-frame><div class="parent-bar-room"><div class="parent-bar-frame"><a class="parent-bar-mark"',
                $this->request('public', '/')['body']);
            self::assertStringContainsString('<header class="parent-bar" data-place="shell" data-frame>', $this->request('root', '/account.php')['body']);
            $framedPackage = ThemePackageValidator::validate($this->request('root', $admin . 'download.php')['body']);
            self::assertSame([1120, 24, 12, 600, 40], [$framedPackage->header?->frame?->width, $framedPackage->header?->frame?->padding,
                $framedPackage->header?->frame?->top, $framedPackage->header?->frame?->narrowMaxWidth, $framedPackage->header?->frame?->narrowMarkHeight]);

            // Removal: Lantern again, and the old revision is gone.
            self::assertSame(200, $this->request('root', $admin . 'remove.php', [])['status']);
            self::assertSame(404, $this->request('public', $framedCssUrl)['status']);
            self::assertStringNotContainsString('installation-theme', $this->request('public', '/')['body']);
            self::assertSame(404, $this->request('root', $admin . 'download.php')['status']);
            $account = $this->request('root', '/account.php')['body'];
            self::assertStringContainsString('<span class="scheme-name">Lantern</span>', $account);
            self::assertStringNotContainsString('data-theme-only-mode', $account);
            self::assertStringContainsString('<p>Every scheme has a light and a dark variant.', $account);
        } finally {
            proc_terminate($process);
            proc_close($process);
        }
    }

    private function login(string $client, string $username, string $password): void
    {
        $this->request($client, '/api/v1/session.php');
        $reply = $this->request($client, '/api/v1/login.php', ['username' => $username, 'password' => $password]);
        self::assertSame(200, $reply['status'], $reply['body']);
    }

    /**
     * @param array{status: int, body: string, headers: array<string, string>} $response
     * @return array<string, mixed>
     */
    private function json(array $response): array
    {
        $decoded = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param ?array<string, mixed> $payload
     * @param array<string, string> $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private function request(string $client, string $path, ?array $payload = null, array $headers = [], bool $multipart = false): array
    {
        $cookie = $this->cookies[$client] ??= $this->temporaryFile();
        $curl = curl_init($this->baseUrl . $path);
        self::assertNotFalse($curl);
        $received = [];
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $cookie,
            CURLOPT_COOKIEJAR => $cookie, CURLOPT_TIMEOUT => 30,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$received): int {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $received[strtolower(trim($name))] = trim($value);
                }
                return strlen($line);
            }]);
        if ($payload !== null) {
            $headers['X-CSRF-Token'] ??= $this->csrf[$client] ?? '';
            if (!$multipart) {
                $headers['Content-Type'] = 'application/json';
            }
            curl_setopt_array($curl, [CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $multipart ? $payload : json_encode((object) $payload, JSON_THROW_ON_ERROR)]);
        }
        if (isset($headers['X-Test-Head'])) {
            curl_setopt($curl, CURLOPT_NOBODY, true);
            unset($headers['X-Test-Head']);
        }
        if ($headers !== []) {
            curl_setopt($curl, CURLOPT_HTTPHEADER, array_map(
                static fn (string $name, string $value): string => $name . ': ' . $value, array_keys($headers), array_values($headers)));
        }
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        self::assertIsString($body, curl_error($curl));
        unset($curl);
        if (str_contains($received['content-type'] ?? '', 'application/json')) {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded) && is_string($decoded['csrf_token'] ?? null)) {
                $this->csrf[$client] = $decoded['csrf_token'];
            }
        }

        return ['status' => $status, 'body' => $body, 'headers' => $received];
    }
}
