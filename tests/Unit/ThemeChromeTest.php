<?php

declare(strict_types=1);
namespace ChitChat\Tests\Unit;

use ChitChat\Theme\ThemeFooter;
use ChitChat\Theme\ThemeHeader;
use ChitChat\Theme\ThemeHeaderFrame;
use ChitChat\Theme\ThemeLink;
use ChitChat\Theme\ThemePresentation;
use ChitChat\Theme\ThemeSwitches;
use ChitChat\View\StatusPage;
use ChitChat\View\ThemeChrome;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * #462 PR 2b: what a theme adds around the pages (the parent-site bar, the footer line, the
 * line above the sign-in lockup), rendered from untrusted package strings. The theme is the
 * spec's fictional "Harbour"; no real brand appears in tests.
 */
final class ThemeChromeTest extends TestCase
{
    private const GOLDEN = '/tests/e2e/fixtures/theme-harbour-chrome.html';

    public static function harbour(): ThemePresentation
    {
        return new ThemePresentation(
            new ThemeSwitches(),
            new ThemeHeader(
                '/theme-fixture/harbour-mark.png',
                'Harbour Collective',
                'https://harbour.example/',
                new ThemeLink('Programme', 'https://harbour.example/programme/'),
            ),
            new ThemeFooter(
                'Part of',
                new ThemeLink('Harbour Collective', 'https://harbour.example/'),
                'Pier 2 · Blue quay',
                [
                    new ThemeLink('Impressum', 'https://harbour.example/impressum/', 'de'),
                    new ThemeLink('Datenschutz', 'https://harbour.example/datenschutz/#chat', 'de'),
                ],
            ),
            'Pier 2 · Blue quay · Chat',
        );
    }

    /** Harbour with a frame for its bar (HarbourTheme::FRAME's numbers). */
    public static function harbourFramed(): ThemePresentation
    {
        $harbour = self::harbour();
        $header = $harbour->header;
        self::assertNotNull($header);

        return new ThemePresentation(
            $harbour->switches,
            new ThemeHeader($header->mark, $header->alt, $header->href, $header->link, new ThemeHeaderFrame(1120, 24, 12, 600, 40)),
            $harbour->footer,
            $harbour->signInEyebrow,
        );
    }

    public function testWithoutAThemeOrAPartNothingIsRendered(): void
    {
        foreach (ThemeChrome::PLACES as $place) {
            self::assertSame('', ThemeChrome::parentBar(null, $place));
        }
        self::assertSame('', ThemeChrome::footerLine(null));
        self::assertSame('', ThemeChrome::signInEyebrow(null));

        $switchesOnly = new ThemePresentation(new ThemeSwitches('lamp'));
        self::assertSame('', ThemeChrome::parentBar($switchesOnly));
        self::assertSame('', ThemeChrome::footerLine($switchesOnly));
        self::assertSame('', ThemeChrome::signInEyebrow($switchesOnly));
        self::assertSame('', ThemeChrome::signInEyebrow(new ThemePresentation(signInEyebrow: "  \n ")));
    }

    public function testTheFictionalThemeRendersAsSpecified(): void
    {
        $theme = self::harbour();
        self::assertSame(
            '<header class="parent-bar" data-place="page">'
            . '<a class="parent-bar-mark" href="https://harbour.example/"><img src="/theme-fixture/harbour-mark.png" alt="Harbour Collective" height="48"></a>'
            . '<a class="parent-bar-link" href="https://harbour.example/programme/">Programme</a></header>',
            ThemeChrome::parentBar($theme),
        );
        self::assertSame(
            '<span class="theme-footer">'
            . '<span class="footer-item">Part of <a href="https://harbour.example/">Harbour Collective</a><span class="footer-separator" aria-hidden="true">&nbsp;·</span></span> '
            . '<span class="footer-item">Pier 2 · Blue quay<span class="footer-separator" aria-hidden="true">&nbsp;·</span></span> '
            . '<span class="footer-item"><a href="https://harbour.example/impressum/" lang="de">Impressum</a><span class="footer-separator" aria-hidden="true">&nbsp;·</span></span> '
            . '<span class="footer-item"><a href="https://harbour.example/datenschutz/#chat" lang="de">Datenschutz</a></span></span>',
            ThemeChrome::footerLine($theme),
        );
        self::assertSame('<p class="sign-in-eyebrow">Pier 2 · Blue quay · Chat</p>', ThemeChrome::signInEyebrow($theme));
    }

    public function testAFrameWrapsTheMarkAndTheLinkAndPutsNoNumberIntoThePage(): void
    {
        $bar = ThemeChrome::parentBar(self::harbourFramed(), 'shell');
        self::assertSame(
            '<header class="parent-bar" data-place="shell" data-frame><div class="parent-bar-room"><div class="parent-bar-frame">'
            . '<a class="parent-bar-mark" href="https://harbour.example/"><img src="/theme-fixture/harbour-mark.png" alt="Harbour Collective" height="48"></a>'
            . '<a class="parent-bar-link" href="https://harbour.example/programme/">Programme</a></div></div></header>',
            $bar,
        );
        // The frame's values are in the theme's stylesheet only.
        self::assertStringNotContainsString('1120', $bar);
        self::assertStringNotContainsString('style', $bar);
        // Without a link the frame holds the mark alone.
        $header = self::harbourFramed()->header;
        self::assertNotNull($header);
        self::assertStringEndsWith(
            'height="48"></a></div></div></header>',
            ThemeChrome::parentBar(new ThemePresentation(header: new ThemeHeader($header->mark, $header->alt, $header->href, null, $header->frame))),
        );
    }

    /**
     * The presentation specs inject this file, since no page renders a theme until PR 4; it
     * must be exactly what the helpers render, so the specs test the real markup.
     */
    public function testTheGoldenFileTheSpecsInjectIsWhatTheHelpersRender(): void
    {
        $theme = self::harbour();
        $expected = "<!-- #462: ThemeChrome's output for the fictional Harbour theme. ThemeChromeTest checks it;"
            . " presentation-theme-hooks.spec.js puts it where the pages render it. -->\n";
        foreach (ThemeChrome::PLACES as $place) {
            $expected .= '<template data-part="parent-bar-' . $place . '">' . ThemeChrome::parentBar($theme, $place) . "</template>\n";
        }
        foreach (ThemeChrome::PLACES as $place) {
            $expected .= '<template data-part="parent-bar-' . $place . '-framed">' . ThemeChrome::parentBar(self::harbourFramed(), $place) . "</template>\n";
        }
        $expected .= '<template data-part="footer-line">' . ThemeChrome::footerLine($theme) . "</template>\n";
        $expected .= '<template data-part="eyebrow">' . ThemeChrome::signInEyebrow($theme) . "</template>\n";

        $golden = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . self::GOLDEN));
        self::assertSame($expected, $golden, 'Regenerate ' . self::GOLDEN . ' from ThemeChrome.');
    }

    public function testEveryStringIsEscaped(): void
    {
        $hostile = '"><script>alert(1)</script>\'';
        $theme = new ThemePresentation(
            header: new ThemeHeader('/mark.png?a="b"&c', $hostile, 'https://harbour.example/?q="x"&y=<z>', new ThemeLink($hostile, 'https://harbour.example/')),
            footer: new ThemeFooter($hostile, new ThemeLink($hostile, 'https://harbour.example/'), $hostile, [new ThemeLink($hostile, 'https://harbour.example/a')]),
            signInEyebrow: $hostile,
        );
        $html = ThemeChrome::parentBar($theme) . ThemeChrome::footerLine($theme) . ThemeChrome::signInEyebrow($theme);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString("'", $html);
        self::assertStringContainsString('&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;&apos;', $html);
        self::assertStringContainsString('src="/mark.png?a=&quot;b&quot;&amp;c"', $html);
        self::assertStringContainsString('href="https://harbour.example/?q=&quot;x&quot;&amp;y=&lt;z&gt;"', $html);
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeAddresses(): iterable
    {
        yield 'http' => ['http://harbour.example/'];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'javascript, upper case, with https in it' => ['JAVASCRIPT:alert("https://x")'];
        yield 'data' => ['data:text/html,<script>alert(1)</script>'];
        yield 'scheme-relative' => ['//harbour.example/'];
        yield 'relative' => ['/rooms'];
        yield 'credentials' => ['https://user:secret@harbour.example/'];
        yield 'no host' => ['https:///path'];
        yield 'space' => ['https://harbour.example/ onmouseover=x'];
        yield 'newline' => ["https://harbour.example/\njavascript:x"];
        yield 'tab in the scheme' => ["ht\ttps://harbour.example/"];
        yield 'backslash' => ['https:\\\\harbour.example\\'];
        yield 'empty' => [''];
        // From the security review of #475.
        yield 'trailing newline' => ["https://harbour.example/\n"];
        yield 'two ports' => ['https://harbour.example:80:80/'];
        yield 'international host not in punycode' => ["https://h\u{00E4}rbour.example/"];
        yield 'C1 control' => ["https://harbour.example/\u{0085}"];
        // From the re-check of #475: the host must be a DNS name.
        yield 'percent-encoded NUL host' => ['https://%00/'];
        yield 'dot host' => ['https://./'];
        yield 'port 0' => ['https://harbour.example:0/'];
        yield 'IPv4 literal' => ['https://192.0.2.1/'];
    }

    #[DataProvider('unsafeAddresses')]
    public function testAnAddressThatIsNotHttpsLosesItsLinkButKeepsItsWords(string $href): void
    {
        $theme = new ThemePresentation(
            header: new ThemeHeader('/mark.png', 'Harbour Collective', $href, new ThemeLink('Programme', $href)),
            footer: new ThemeFooter('Part of', new ThemeLink('Harbour Collective', $href), null, [new ThemeLink('Impressum', $href, 'de')]),
        );
        $bar = ThemeChrome::parentBar($theme);
        $footer = ThemeChrome::footerLine($theme);
        self::assertStringNotContainsString('href=', $bar . $footer);
        // The mark stays, unlinked; an extra link without an address is left out entirely.
        self::assertStringContainsString('<span class="parent-bar-mark"><img src="/mark.png" alt="Harbour Collective" height="48"></span>', $bar);
        self::assertStringNotContainsString('Programme', $bar);
        self::assertSame('<span class="theme-footer"><span class="footer-item">Part of Harbour Collective</span></span>', $footer);
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeMarks(): iterable
    {
        yield 'another site' => ['https://elsewhere.example/mark.png'];
        yield 'scheme-relative' => ['//elsewhere.example/mark.png'];
        yield 'backslash' => ['/\\elsewhere.example/mark.png'];
        yield 'relative' => ['images/harbour-mark.png'];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'data' => ['data:image/svg+xml,<svg onload=alert(1)>'];
        yield 'space' => ['/mark.png onerror=alert(1)'];
        yield 'empty' => [''];
        // $ also matches before a final newline; the pattern ends in \z (security review of #475).
        yield 'trailing newline' => ["/mark.png\n"];
    }

    #[DataProvider('unsafeMarks')]
    public function testAMarkThatIsNotAPathOnThisSiteDropsTheBar(string $mark): void
    {
        $theme = new ThemePresentation(header: new ThemeHeader($mark, 'Harbour Collective', 'https://harbour.example/'));
        self::assertSame('', ThemeChrome::parentBar($theme));
    }

    public function testALanguageIsWrittenOnlyWhenItIsALanguageTag(): void
    {
        $footer = static fn (?string $lang): string => ThemeChrome::footerLine(new ThemePresentation(
            footer: new ThemeFooter('Part of', new ThemeLink('Harbour', 'https://harbour.example/'), null, [new ThemeLink('Impressum', 'https://harbour.example/i', $lang)]),
        ));
        self::assertStringContainsString('<a href="https://harbour.example/i" lang="de">', $footer('de'));
        self::assertStringContainsString('<a href="https://harbour.example/i" lang="de-CH">', $footer('de-CH'));
        self::assertStringContainsString('<a href="https://harbour.example/i">', $footer(null));
        foreach (['de" onclick="x', 'd', 'deutsch', 'de_DE', '', "de\n"] as $bad) {
            self::assertStringContainsString('<a href="https://harbour.example/i">', $footer($bad), $bad);
        }
    }

    public function testAnUnknownPlaceIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ThemeChrome::parentBar(self::harbour(), 'top" onload="x');
    }

    public function testTheStatusPageCarriesItsCallersBar(): void
    {
        self::assertStringNotContainsString('parent-bar', StatusPage::render(404, 'Garden Chat'));
        $html = StatusPage::render(404, 'Garden Chat', '/', self::harbour());
        self::assertMatchesRegularExpression('/<body class="status-page-body">\s*<header class="parent-bar" data-place="page">/', $html);
    }

    /**
     * Every page carries the bar where it belongs: right after <body> on a page of its own,
     * after the skip link in the app shell (AppShell::open), and in front of the sign-in
     * screen on index.php. A new page without it fails here.
     */
    public function testEveryPageTemplatePlacesTheBar(): void
    {
        $root = dirname(__DIR__, 2);
        $files = array_merge(glob($root . '/public/*.php') ?: [], glob($root . '/src/View/*.php') ?: []);
        $checked = 0;
        $current = '\\ChitChat\\Theme\\ThemePresentation::current($config)';
        foreach ($files as $file) {
            $source = str_replace("\r\n", "\n", (string) file_get_contents($file));
            if (preg_match_all('/<body\b[^>]*>/', $source, $bodies) === 0) {
                continue;
            }
            $name = basename($file);
            foreach ($bodies[0] as $body) {
                $checked++;
                $afterBody = substr($source, strpos($source, $body) + strlen($body), 400);
                $ownBar = str_starts_with(ltrim($afterBody), '<?= \\ChitChat\\View\\ThemeChrome::parentBar(' . $current . ') ?>')
                    || str_starts_with(ltrim($afterBody), '{$parentBar}');
                if ($ownBar) {
                    continue;
                }
                self::assertStringContainsString('\\ChitChat\\View\\AppShell::open(', $source, $name . ' has a <body> without the parent bar');
                self::assertStringContainsString('config: $config', $source, $name . ' opens the shell without its config, so without the bar');
            }
            if ($name === 'index.php') {
                self::assertStringContainsString("<div class=\"auth-frame\">\n  <?= \\ChitChat\\View\\ThemeChrome::parentBar({$current}, 'auth') ?>", $source);
                self::assertStringContainsString("ThemeChrome::signInEyebrow({$current}) ?>\n        <?= \\ChitChat\\View\\Lockup::html(\$config, 'auth-title') ?>", $source);
            }
        }
        self::assertSame(18, $checked);
    }
}
