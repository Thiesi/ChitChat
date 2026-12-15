<?php

declare(strict_types=1);

namespace ChitChat\Tests\Unit;

use ChitChat\Http\ApiException;
use ChitChat\SearchEngines\SearchEngines;
use PHPUnit\Framework\TestCase;

/** robots.txt, sitemap.xml and the additional public pages (#504). */
final class SearchEnginesTest extends TestCase
{
    private const ORIGIN = 'https://chat.example.org';
    private const POLICIES = ['/rules.php', '/privacy.php'];

    public function testNotChosenServesNoRobotsFile(): void
    {
        self::assertNull(SearchEngines::robots(null, self::POLICIES, ['/about'], self::ORIGIN));
    }

    public function testIndexingOpensOnlyThePublicPagesAndWhatTheyNeedToRender(): void
    {
        $robots = (string) SearchEngines::robots(SearchEngines::INDEX, self::POLICIES, ['/app/privacy'], self::ORIGIN);
        self::assertStringEndsWith("\nSitemap: https://chat.example.org/sitemap.xml\n", $robots);
        $rules = self::rules($robots);

        $open = ['/', '/rules.php', '/privacy.php', '/app/privacy', '/assets/css/app.css', '/assets/app-icons/icon-192.png',
            '/favicon.ico', '/favicon.svg', '/apple-touch-icon.png', '/manifest.php',
            '/installation-icon.php?revision=abc&size=192', '/installation-theme-css.php?revision=3',
            '/installation-theme-font.php?revision=3&font=1', '/installation-theme-mark.php?revision=3'];
        foreach ($open as $path) {
            self::assertTrue(self::allowed($rules, $path), $path . ' must be open.');
        }
        // Longest match: "/$" opens the front page and nothing under it, a query string
        // included; documents that aren't hosted, the embedded views and every app address stay closed.
        $closed = ['/?mfa=continue', '/?anything', '/index.php', '/terms.php', '/legal-notice.php', '/rules.php?embedded=1',
            '/privacy.php?embedded=1', '/app/privacy/more', '/app/privacy?x=1', '/account.php', '/messages.php', '/admin.php',
            '/admin-settings.php', '/moderation.php', '/search.php', '/notifications.php', '/api/v1/session.php',
            '/api/v1/attachments/download.php?id=1', '/api/v1/avatars/show.php?user_id=7', '/metrics.php', '/health.php',
            '/native-auth.php', '/choose-username.php', '/installation-theme-license.php', '/sitemap.xml.bak', '/sw.js'];
        foreach ($closed as $path) {
            self::assertFalse(self::allowed($rules, $path), $path . ' must be closed.');
        }
    }

    public function testKeepingOutLetsChitChatPagesBeCrawledSoTheirNoindexIsSeen(): void
    {
        $robots = (string) SearchEngines::robots(SearchEngines::KEEP_OUT, self::POLICIES, [], self::ORIGIN);
        self::assertSame("User-agent: *\nDisallow:\n", $robots);
        self::assertTrue(self::allowed(self::rules($robots), '/account.php'));

        // The additional pages can't carry ChitChat's noindex, so they're disallowed instead.
        $robots = (string) SearchEngines::robots(SearchEngines::KEEP_OUT, self::POLICIES, ['/app/privacy', '/about'], self::ORIGIN);
        self::assertStringNotContainsString('Sitemap', $robots);
        $rules = self::rules($robots);
        self::assertFalse(self::allowed($rules, '/app/privacy'));
        self::assertFalse(self::allowed($rules, '/about'));
        self::assertTrue(self::allowed($rules, '/'));
        self::assertTrue(self::allowed($rules, '/rules.php'));
    }

    public function testTheSitemapListsTheFrontPageTheHostedDocumentsAndTheAdditionalPages(): void
    {
        $xml = SearchEngines::sitemap(self::ORIGIN, [
            ['path' => '/rules.php', 'updated_at' => '2026-12-01T10:00:00+00:00'],
            ['path' => '/privacy.php', 'updated_at' => null],
        ], ['/app/privacy', '/a@b&more']);
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($xml));
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $locations = [];
        foreach ($xpath->query('/s:urlset/s:url/s:loc') ?: [] as $node) {
            $locations[] = $node->textContent;
        }
        self::assertSame([
            'https://chat.example.org/',
            'https://chat.example.org/rules.php',
            'https://chat.example.org/privacy.php',
            'https://chat.example.org/app/privacy',
            'https://chat.example.org/a@b&more',
        ], $locations);
        self::assertSame(['2026-12-01T10:00:00+00:00'], array_map(
            static fn (\DOMNode $node): string => $node->textContent,
            iterator_to_array($xpath->query('//s:lastmod') ?: []),
        ));
    }

    public function testAdditionalPagesAreSameOriginPathsOnly(): void
    {
        self::assertSame(['/app/privacy', '/about/'], SearchEngines::normalizeExtraPaths(['  /app/privacy ', '', '/about/', '/app/privacy']));
        self::assertSame(['/a-b_c.d~e/f(1)', '/x;y=1', '/user@home', "/it's+ok!"], SearchEngines::normalizeExtraPaths(['/a-b_c.d~e/f(1)', '/x;y=1', '/user@home', "/it's+ok!"]));

        $refused = [
            'https://elsewhere.example/page', '//elsewhere.example/page', 'about', '/', '/a b', '/a?b=1', '/a#b',
            '/a//b', '/a/../b', '/./a', '/%2e%2e/a', '/a*', '/a$', '/%zz', '/api/v1/session.php', '/assets/x.css',
            // A comma was once a list separator on the way to the database (#505 review), and a
            // percent-escape could hide one of ChitChat's own addresses.
            '/a,@evil.example', '/a,/account.php,/b', '/%61pi/v1/x', '/%2Fapi', '/caf%C3%A9', '@evil.example',
            '/account.php', '/rules.php', '/x.php/extra', '/robots.txt', '/sitemap.xml', '/' . str_repeat('a', 200), "/a\nb", 7,
        ];
        foreach ($refused as $path) {
            try {
                SearchEngines::normalizeExtraPaths([$path]);
                self::fail('Expected ' . var_export($path, true) . ' to be refused.');
            } catch (ApiException $exception) {
                self::assertSame([422, 'validation_error'], [$exception->status, $exception->errorCode], var_export($path, true));
            }
        }

        try {
            SearchEngines::normalizeExtraPaths(array_map(static fn (int $i): string => '/page-' . $i, range(1, 11)));
            self::fail('Expected at most ten.');
        } catch (ApiException $exception) {
            self::assertStringContainsString('at most 10', $exception->getMessage());
        }
    }

    public function testAPublicPageIsIndexableOnlyAtItsOneAddress(): void
    {
        self::assertTrue(SearchEngines::atCanonicalAddress(['REQUEST_URI' => '/'], '/'));
        self::assertTrue(SearchEngines::atCanonicalAddress(['REQUEST_URI' => '/privacy.php'], '/privacy.php'));
        $variants = [
            ['//', '/'], ['/index.php', '/'], ['/?mfa=continue', '/'], ['/?', '/'],
            ['/privacy.php/x', '/privacy.php'], ['//privacy.php', '/privacy.php'],
            ['/privacy.php?embedded=1', '/privacy.php'], ['/privacy.php?', '/privacy.php'], ['/PRIVACY.php', '/privacy.php'],
        ];
        foreach ($variants as [$uri, $canonical]) {
            self::assertFalse(SearchEngines::atCanonicalAddress(['REQUEST_URI' => $uri], $canonical), $uri);
        }
        self::assertFalse(SearchEngines::atCanonicalAddress([], '/'));
    }

    public function testPostgresTextArraysAreRead(): void
    {
        self::assertSame([], SearchEngines::parseTextArray('{}'));
        self::assertSame(['/a', '/b'], SearchEngines::parseTextArray('{/a,/b}'));
        self::assertSame(['/a b', '/c'], SearchEngines::parseTextArray('{"/a b",/c}'));
    }

    /**
     * The rules for `User-agent: *`, as Google and Bing read them (RFC 9309 plus `$`).
     *
     * @return list<array{allow: bool, pattern: string}>
     */
    private static function rules(string $robots): array
    {
        $rules = [];
        foreach (explode("\n", $robots) as $line) {
            if (preg_match('/\A(Allow|Disallow):\s*(.*)\z/', $line, $match) === 1 && $match[2] !== '') {
                $rules[] = ['allow' => $match[1] === 'Allow', 'pattern' => $match[2]];
            }
        }

        return $rules;
    }

    /**
     * The longest matching pattern decides; on a tie, Allow wins. No match: allowed.
     *
     * @param list<array{allow: bool, pattern: string}> $rules
     */
    private static function allowed(array $rules, string $url): bool
    {
        $best = null;
        foreach ($rules as $rule) {
            $anchored = str_ends_with($rule['pattern'], '$');
            $body = $anchored ? substr($rule['pattern'], 0, -1) : $rule['pattern'];
            $regex = '#\A' . str_replace('\*', '.*', preg_quote($body, '#')) . ($anchored ? '\z' : '') . '#';
            if (preg_match($regex, $url) !== 1) {
                continue;
            }
            $length = strlen($rule['pattern']);
            if ($best === null || $length > $best['length'] || ($length === $best['length'] && $rule['allow'])) {
                $best = ['length' => $length, 'allow' => $rule['allow']];
            }
        }

        return $best === null || $best['allow'];
    }
}
