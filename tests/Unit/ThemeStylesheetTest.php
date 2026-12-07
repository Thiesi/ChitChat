<?php

declare(strict_types=1);

namespace ChitChat\Tests\Unit;

use ChitChat\Tests\Support\HarbourTheme;
use ChitChat\Theme\Storage\StoredTheme;
use ChitChat\Theme\Storage\ThemeStylesheet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * The stored theme read back and the stylesheet generated from it (#462 PR 4). Neither needs a
 * PHP extension; both work from the stored manifest only.
 */
final class ThemeStylesheetTest extends TestCase
{
    private const REVISION = 'a3f1c2d4e5b60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

    public function testTheHarbourStylesheetSetsItsTokensFromValuesOnly(): void
    {
        $css = ThemeStylesheet::render(self::harbour());

        self::assertStringContainsString(":root:not([data-scheme]) {\n  --ground: #0b0d10;\n", $css);
        self::assertStringContainsString("  --accent-stripe: #2f81f7;\n", $css);
        self::assertStringNotContainsString('data-theme="light"', $css, 'A dark-only theme has no light block.');
        self::assertStringContainsString('  --display-font: "ChitChat Theme Font 1", ui-sans-serif', $css);
        self::assertStringContainsString('  --machine-font: "ChitChat Theme Font 3", ui-monospace', $css);
        self::assertStringContainsString("  --display-case: uppercase;\n", $css);
        self::assertStringContainsString("  --display-tracking: 0.04em;\n", $css);
        self::assertStringContainsString("  --body-weight: 300;\n", $css);
        self::assertStringContainsString("  --radius-bubble: 0.125rem;\n", $css);
        self::assertStringContainsString("  --radius-1: 0rem;\n", $css);
        self::assertStringContainsString("  --radius-pill: 999px;\n", $css);
        // Fonts by number: file 3 is the variable body font, with its range.
        self::assertStringContainsString('@font-face { font-family: "ChitChat Theme Font 2"; src: url("/installation-theme-font.php?revision=' . self::REVISION . '&file=3") format("woff2"); font-weight: 100 900;', $css);
        self::assertStringContainsString('src: url("/installation-theme-font.php?revision=' . self::REVISION . '&file=1") format("woff2"); font-weight: 600;', $css);
        self::assertSame(4, substr_count($css, '@font-face'));
    }

    public function testALightAndDarkThemeGetsALightBlockAMemberSchemeStillWins(): void
    {
        $manifest = HarbourTheme::manifest();
        $manifest['modes'] = ['light', 'dark'];
        $manifest['colors']['light'] = array_merge(HarbourTheme::DARK, ['ground' => '#f5f7fa', 'text' => '#111418']);

        $css = ThemeStylesheet::render(StoredTheme::read(self::REVISION, $manifest, true));

        self::assertStringContainsString(":root[data-theme=\"light\"]:not([data-scheme]) {\n  --ground: #f5f7fa;\n", $css);
        self::assertLessThan(strpos($css, 'data-theme="light"'), strpos($css, ':root:not([data-scheme])'));
    }

    public function testNoStringFromThePackageEverReachesTheStylesheet(): void
    {
        $hostile = '} body { display: none; } </style><script>x</script> url(https://evil.example/x) @import "y";';
        $manifest = HarbourTheme::manifest();
        $manifest['name'] = $hostile;
        $manifest['version'] = $hostile;
        $manifest['about'] = $hostile;
        $manifest['fonts'][0]['family'] = $hostile;
        $manifest['header']['alt'] = $hostile;
        $manifest['header']['link']['label'] = $hostile;
        $manifest['footer']['lead'] = $hostile;
        $manifest['footer']['note'] = $hostile;
        $manifest['footer']['links'][0]['label'] = $hostile;
        $manifest['sign_in']['eyebrow'] = $hostile;

        $css = ThemeStylesheet::render(StoredTheme::read(self::REVISION, $manifest, true));

        foreach (['evil.example', '</style>', '<script', '@import', 'display: none', 'Harbour', 'harbour'] as $needle) {
            self::assertStringNotContainsString($needle, $css);
        }
        // The only url()s are ChitChat's own font addresses.
        self::assertSame(4, substr_count($css, 'url('));
        self::assertSame(4, substr_count($css, 'url("/installation-theme-font.php?revision=' . self::REVISION . '&file='));
    }

    /** @return iterable<string, array{float, string}> */
    public static function numbers(): iterable
    {
        yield 'tiny negative' => [-0.00001, '0'];
        yield 'tiny positive' => [0.00001, '0'];
        yield 'tracking' => [0.04, '0.04'];
        yield 'negative tracking' => [-0.02, '-0.02'];
        yield 'four decimals' => [0.0625, '0.0625'];
        yield 'rounded' => [0.123456, '0.1235'];
        yield 'whole' => [2.0, '2'];
        yield 'ten' => [10.0, '10'];
        yield 'zero' => [0.0, '0'];
        yield 'negative zero' => [-0.0, '0'];
    }

    #[DataProvider('numbers')]
    public function testANumberIsAlwaysFixedPointNeverAnExponent(float $value, string $css): void
    {
        self::assertSame($css, ThemeStylesheet::number($value));
        self::assertDoesNotMatchRegularExpression('/[eE]/', ThemeStylesheet::number($value));
    }

    /** @return iterable<string, array{callable(array<string, mixed>): array<string, mixed>}> */
    public static function tamperedManifests(): iterable
    {
        yield 'a colour with a newline' => [static function (array $m): array { $m['colors']['dark']['text'] = "#d8dde5\n"; return $m; }];
        yield 'a colour with CSS after it' => [static function (array $m): array { $m['colors']['dark']['text'] = '#d8dde5; } body {'; return $m; }];
        yield 'an unknown colour role' => [static function (array $m): array { $m['colors']['dark']['--evil'] = '#000000'; return $m; }];
        yield 'a missing required role' => [static function (array $m): array { unset($m['colors']['dark']['text']); return $m; }];
        yield 'colours for an undeclared mode' => [static function (array $m): array { $m['colors']['light'] = HarbourTheme::DARK; return $m; }];
        yield 'an unknown mode' => [static function (array $m): array { $m['modes'] = ['dim']; return $m; }];
        yield 'an unknown format' => [static function (array $m): array { $m['format'] = 2; return $m; }];
        yield 'a weight as text' => [static function (array $m): array { $m['type']['body']['weight'] = '300; color: red'; return $m; }];
        yield 'a weight out of range' => [static function (array $m): array { $m['type']['body']['weight'] = 1000; return $m; }];
        yield 'tracking as text' => [static function (array $m): array { $m['type']['display']['tracking'] = '0.04em; x'; return $m; }];
        yield 'tracking out of range' => [static function (array $m): array { $m['type']['display']['tracking'] = 1.5; return $m; }];
        yield 'an unknown case' => [static function (array $m): array { $m['type']['display']['case'] = 'capitalize'; return $m; }];
        yield 'an unknown fallback' => [static function (array $m): array { $m['fonts'][0]['fallback'] = 'cursive'; return $m; }];
        yield 'an unknown font' => [static function (array $m): array { $m['type']['body']['font'] = 'nope'; return $m; }];
        yield 'an unknown radius' => [static function (array $m): array { $m['shape']['radius-evil'] = 1; return $m; }];
        yield 'a radius as text' => [static function (array $m): array { $m['shape']['radius-1'] = '1rem; x'; return $m; }];
        yield 'pill on another radius' => [static function (array $m): array { $m['shape']['radius-1'] = 'pill'; return $m; }];
        yield 'an unknown type role' => [static function (array $m): array { $m['type']['evil'] = ['weight' => 400]; return $m; }];
        yield 'an unknown presence style' => [static function (array $m): array { $m['switches']['presence_style'] = 'spotlight'; return $m; }];
        yield 'a switch as text' => [static function (array $m): array { $m['switches']['warm_glow'] = 'false'; return $m; }];
        yield 'empty text' => [static function (array $m): array { $m['footer']['lead'] = ''; return $m; }];
        yield 'too many font files' => [static function (array $m): array {
            $m['fonts'][1]['files'] = array_fill(0, 5, ['file' => 'fonts/x.woff2', 'weight' => 400]);
            return $m;
        }];
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $tamper */
    #[DataProvider('tamperedManifests')]
    public function testAStoredManifestIsCheckedAgainWhenItIsRead(callable $tamper): void
    {
        $this->expectException(UnexpectedValueException::class);
        StoredTheme::read(self::REVISION, $tamper(HarbourTheme::manifest()), true);
    }

    public function testAHeaderWithoutAStoredMarkIsRefused(): void
    {
        $this->expectException(UnexpectedValueException::class);
        StoredTheme::read(self::REVISION, HarbourTheme::manifest(), false);
    }

    public function testKeyOrderDoesNotMatterAsJsonbReordersKeys(): void
    {
        $manifest = HarbourTheme::manifest();
        $manifest['colors']['dark'] = array_reverse($manifest['colors']['dark'], true);
        $reordered = array_reverse($manifest, true);

        self::assertSame(ThemeStylesheet::render(self::harbour()), ThemeStylesheet::render(StoredTheme::read(self::REVISION, $reordered, true)));
    }

    public function testThePresentationCarriesTheModesRevisionAndServedMark(): void
    {
        $presentation = self::harbour()->presentation();

        self::assertSame(['dark'], $presentation->modes);
        self::assertSame(self::REVISION, $presentation->revision);
        self::assertSame('/installation-theme-mark.php?revision=' . self::REVISION, $presentation->header?->mark);
        self::assertSame('lamp', $presentation->switches->presenceStyle);
        self::assertSame('Pier 2 · Blue quay · Chat', $presentation->signInEyebrow);
        self::assertSame('de', $presentation->footer?->links[0]->lang);
    }

    private static function harbour(): StoredTheme
    {
        // Through JSON, as the database hands it back.
        $manifest = json_decode((string) json_encode(HarbourTheme::manifest(), JSON_PRESERVE_ZERO_FRACTION), true);
        self::assertIsArray($manifest);

        return StoredTheme::read(self::REVISION, $manifest, true);
    }
}
