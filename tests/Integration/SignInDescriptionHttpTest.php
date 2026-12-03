<?php

declare(strict_types=1);

namespace ChitChat\Tests\Integration;

use ChitChat\Admin\SignInDescriptionService;
use ChitChat\Auth\AuthService;
use ChitChat\Tests\Support\PhpHttpFixture;
use ChitChat\Tests\Support\TestScratch;

/**
 * #429 against a real PHP server: the sign-in description is in the sign-in
 * page's first HTML (no scripts needed), escaped and with its own language;
 * session.php carries it; only a stepped-up Super-Administrator changes it;
 * and the lockup's "on ChitChat" line can be hidden.
 */
final class SignInDescriptionHttpTest extends DatabaseTestCase
{
    private string $baseUrl;
    /** @var array<string,string> */
    private array $csrf = [];
    /** @var array<string,string> */
    private array $cookies = [];

    public function testTheDescriptionIsServerRenderedEscapedAndOnlyEditableByAStepUpSuperAdministrator(): void
    {
        $auth = new AuthService($this->pdo, $this->config);
        $auth->register('Root', 'a very secure password', '127.0.0.1');
        $auth->register('Member', 'another secure password', '127.0.0.2');
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertIsResource($socket, $errorMessage);
        $address = stream_socket_get_name($socket, false);
        self::assertIsString($address);
        fclose($socket);
        $this->baseUrl = 'http://' . $address;
        $log = TestScratch::file('sign-in-description-http-log');
        $sessions = TestScratch::directory('sign-in-description-http-sessions');
        $process = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $sessions,
            '-S', $address, '-t', dirname(__DIR__, 2) . '/public'],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        try {
            PhpHttpFixture::waitUntilReady($process, $address, $log);

            // Nothing set: the sign-in page and the session are as before.
            [$status, $page] = $this->raw('/');
            self::assertSame(200, $status);
            self::assertStringNotContainsString('auth-description', $page);
            [, $session] = $this->request('anonymous', '/api/v1/session.php');
            self::assertArrayHasKey('sign_in_description', $session);
            self::assertNull($session['sign_in_description']);
            self::assertNull($session['sign_in_description_lang']);

            $this->login('root', 'Root', 'a very secure password');
            $this->login('member', 'Member', 'another secure password');
            $description = ['text' => "  Wir sind <b>TalkSquare</b> & \"Freunde\".\r\nSeit 2026.\r\n\r\n<script>alert(1)</script>\r\n", 'lang' => 'de'];
            [$status, $error] = $this->request('member', '/api/v1/admin/settings/sign-in-description/get.php');
            self::assertSame(403, $status);
            self::assertSame('forbidden', $error['error']['code']);
            [$status, $error] = $this->request('member', '/api/v1/admin/settings/sign-in-description/update.php', $description);
            self::assertSame(403, $status);
            self::assertSame('forbidden', $error['error']['code']);
            [$status, $error] = $this->request('root', '/api/v1/admin/settings/sign-in-description/update.php', $description);
            self::assertSame(403, $status);
            self::assertSame('step_up_required', $error['error']['code']);
            self::assertSame(200, $this->request('root', '/api/v1/step-up.php', ['password' => 'a very secure password'])[0]);

            [$status, $saved] = $this->request('root', '/api/v1/admin/settings/sign-in-description/update.php', $description);
            self::assertSame(200, $status);
            $stored = "Wir sind <b>TalkSquare</b> & \"Freunde\".\nSeit 2026.\n\n<script>alert(1)</script>";
            self::assertSame(['text' => $stored, 'lang' => 'de', 'maximum_length' => 1000], $saved['sign_in_description']);

            // In the first HTML, after the card, escaped, with a <br> for the single break.
            [, $page] = $this->raw('/');
            self::assertStringContainsString(
                '<div class="auth-description-text" lang="de"><p>Wir sind &lt;b&gt;TalkSquare&lt;/b&gt; &amp; &quot;Freunde&quot;.<br>Seit 2026.</p>'
                . '<p>&lt;script&gt;alert(1)&lt;/script&gt;</p></div></section>',
                $page,
            );
            self::assertStringNotContainsString('<script>alert(1)</script>', $page);
            self::assertMatchesRegularExpression('#<h2 id="auth-description-title" class="auth-description-title">About [^<]+</h2>#', $page);
            $card = strpos($page, '<section class="auth-card">');
            $own = strpos($page, '<section class="auth-description"');
            $footer = strpos($page, 'class="powered-by"');
            self::assertIsInt($card);
            self::assertIsInt($own);
            self::assertIsInt($footer);
            self::assertTrue($card < $own && $own < $footer, 'The description follows the card, inside the layout.');

            // The session carries the stored text and its language.
            [, $session] = $this->request('anonymous', '/api/v1/session.php');
            self::assertSame($stored, $session['sign_in_description']);
            self::assertSame('de', $session['sign_in_description_lang']);

            // The audit says that it changed, not what it says.
            $audit = (string) $this->pdo->query("SELECT metadata_json::text FROM audit_log WHERE action = 'system.sign_in_description_updated' ORDER BY id DESC LIMIT 1")->fetchColumn();
            self::assertStringContainsString('"new_length": ' . mb_strlen($stored), $audit);
            self::assertStringNotContainsString('Freunde', $audit);

            foreach ([
                ['text' => str_repeat('a', 1001), 'lang' => 'en'],
                ['text' => 'Hello', 'lang' => 'fr'],
                ['text' => 42, 'lang' => 'en'],
                ['text' => "Bell\x07", 'lang' => 'en'],
            ] as $invalid) {
                [$status, $error] = $this->request('root', '/api/v1/admin/settings/sign-in-description/update.php', $invalid);
                self::assertSame(400, $status, (string) json_encode($invalid));
                self::assertSame('validation_error', $error['error']['code']);
            }
            self::assertSame(1000, mb_strlen((string) ($this->request('root', '/api/v1/admin/settings/sign-in-description/update.php',
                ['text' => str_repeat('ü', 1000), 'lang' => 'de'])[1]['sign_in_description']['text'] ?? '')));

            // Partial saves: an omitted field is unchanged (#429 review).
            $endpoint = '/api/v1/admin/settings/sign-in-description/update.php';
            self::assertSame(200, $this->request('root', $endpoint, ['text' => 'Ein Text', 'lang' => 'de'])[0]);
            [, $langOnly] = $this->request('root', $endpoint, ['lang' => 'en']);
            self::assertSame(['text' => 'Ein Text', 'lang' => 'en', 'maximum_length' => 1000], $langOnly['sign_in_description']);
            [, $textOnly] = $this->request('root', $endpoint, ['text' => 'Another text']);
            self::assertSame(['text' => 'Another text', 'lang' => 'en', 'maximum_length' => 1000], $textOnly['sign_in_description']);

            // An explicit null removes it; so does empty text.
            [, $removed] = $this->request('root', $endpoint, ['text' => null]);
            self::assertNull($removed['sign_in_description']['text']);
            self::assertSame(200, $this->request('root', $endpoint, ['text' => 'Again'])[0]);
            self::assertSame(200, $this->request('root', $endpoint, ['text' => "  \n "])[0]);
            self::assertNull((new SignInDescriptionService($this->pdo))->current());
            self::assertStringNotContainsString('auth-description', $this->raw('/')[1]);

            // The lockup's "on ChitChat" line: shown for a renamed installation, hidden on request, kept when omitted.
            $rename = static fn (array $extra = []): array => ['application_name' => 'TalkSquare'] + $extra;
            self::assertSame(200, $this->request('root', '/api/v1/admin/settings/application-name/update.php', $rename())[0]);
            self::assertStringContainsString('<p class="lockup-sub">on ChitChat</p>', $this->raw('/')[1]);
            [$status, $named] = $this->request('root', '/api/v1/admin/settings/application-name/update.php', $rename(['show_platform_line' => false]));
            self::assertSame(200, $status, json_encode($named, JSON_UNESCAPED_SLASHES) . "\n" . (string) @file_get_contents($log));
            self::assertFalse($named['application_name']['show_platform_line']);
            self::assertStringNotContainsString('lockup-sub', $this->raw('/')[1]);
            self::assertStringNotContainsString('lockup-sub', $this->raw('/restore-account.php')[1]);
            self::assertSame(200, $this->request('root', '/api/v1/admin/settings/application-name/update.php', $rename())[0]);
            self::assertStringNotContainsString('lockup-sub', $this->raw('/')[1], 'Omitting the field leaves the choice as it is.');
            [$status, $error] = $this->request('root', '/api/v1/admin/settings/application-name/update.php', $rename(['show_platform_line' => 'no']));
            self::assertSame(400, $status);
            self::assertSame('validation_error', $error['error']['code']);
            self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'system.platform_line_updated'")->fetchColumn());

            // Only the line, without application_name: the name stays, and no rename is run or audited (#429 review).
            $renames = static fn (\PDO $pdo): int => (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'system.application_name_updated'")->fetchColumn();
            $before = $renames($this->pdo);
            [$status, $lineOnly] = $this->request('root', '/api/v1/admin/settings/application-name/update.php', ['show_platform_line' => true]);
            self::assertSame(200, $status);
            self::assertSame('TalkSquare', $lineOnly['application_name']['override']);
            self::assertTrue($lineOnly['application_name']['show_platform_line']);
            self::assertSame($before, $renames($this->pdo));
            self::assertStringContainsString('<p class="lockup-sub">on ChitChat</p>', $this->raw('/')[1]);
            // An explicit null still restores the server default, as before.
            [, $restored] = $this->request('root', '/api/v1/admin/settings/application-name/update.php', ['application_name' => null]);
            self::assertNull($restored['application_name']['override']);
        } finally {
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
            }
            proc_close($process);
            TestScratch::remove($log);
            TestScratch::remove($sessions);
            foreach ($this->cookies as $cookie) {
                TestScratch::remove($cookie);
            }
        }
    }

    private function login(string $client, string $username, string $password): void
    {
        $this->request($client, '/api/v1/session.php');
        self::assertSame(200, $this->request($client, '/api/v1/login.php', ['username' => $username, 'password' => $password])[0]);
    }

    /** @return array{int,string} */
    private function raw(string $path): array
    {
        $curl = curl_init($this->baseUrl . $path);
        self::assertNotFalse($curl);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        self::assertIsString($body, curl_error($curl));
        return [$status, $body];
    }

    /** @param ?array<string,mixed> $payload @return array{int,array<string,mixed>} */
    private function request(string $client, string $path, ?array $payload = null): array
    {
        $cookie = $this->cookies[$client] ??= TestScratch::file('sign-in-description-cookie-' . $client);
        $curl = curl_init($this->baseUrl . $path);
        self::assertNotFalse($curl);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $cookie,
            CURLOPT_COOKIEJAR => $cookie, CURLOPT_TIMEOUT => 10]);
        if ($payload !== null) {
            curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . ($this->csrf[$client] ?? '')]]);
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
