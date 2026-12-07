<?php

declare(strict_types=1);

namespace ChitChat\Tests\Unit;

use ChitChat\Theme\Storage\ThemeStylesheet;
use ChitChat\Theme\ThemeAssets;
use ChitChat\Theme\ThemePresentation;
use ChitChat\Theme\ThemeSwitches;
use PHPUnit\Framework\TestCase;

/** The theme stylesheet link on every page, and the modes attribute theme.js reads (#462 PR 4). */
final class ThemeAssetsTest extends TestCase
{
    private const REVISION = 'a3f1c2d4e5b60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

    public function testTheLinkCarriesOnlyTheRevision(): void
    {
        self::assertSame('', ThemeAssets::link(null));
        self::assertSame('', ThemeAssets::link(new ThemePresentation()), 'A theme that is not stored has no stylesheet.');
        self::assertSame('', ThemeAssets::link(new ThemePresentation(revision: 'abc" onload="x')));
        self::assertSame('<link rel="stylesheet" href="/installation-theme-css.php?revision=' . self::REVISION . '&amp;v=' . ThemeStylesheet::VERSION . '">',
            ThemeAssets::link(new ThemePresentation(revision: self::REVISION)));
    }

    public function testTheStylesheetAddressChangesWithTheGeneratorVersion(): void
    {
        // The stylesheet is cached as immutable: a release that changes the generator's output
        // bumps ThemeStylesheet::VERSION, and browsers fetch the new address.
        self::assertSame('/installation-theme-css.php?revision=' . self::REVISION . '&v=' . ThemeStylesheet::VERSION, ThemeAssets::stylesheetUrl(self::REVISION));
        self::assertNotSame(ThemeAssets::stylesheetUrl(self::REVISION), ThemeAssets::stylesheetUrl(self::REVISION, ThemeStylesheet::VERSION + 1));
        self::assertStringEndsWith('&v=' . (ThemeStylesheet::VERSION + 1), ThemeAssets::stylesheetUrl(self::REVISION, ThemeStylesheet::VERSION + 1));
    }

    public function testEveryPageThatLoadsTokensLoadsTheThemeStylesheetRightAfter(): void
    {
        $root = dirname(__DIR__, 2);
        $files = array_merge(glob($root . '/public/*.php') ?: [], glob($root . '/src/View/*.php') ?: []);
        $checked = 0;
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            $lines = preg_split('/\R/', $source) ?: [];
            foreach ($lines as $index => $line) {
                if (!str_contains($line, 'href="/assets/css/tokens.css"')) {
                    continue;
                }
                ++$checked;
                $next = trim($lines[$index + 1] ?? '');
                self::assertTrue(
                    $next === '<?= \ChitChat\Theme\ThemeAssets::link(\ChitChat\Theme\ThemePresentation::current($config)) ?>' || $next === '{$themeStylesheet}',
                    basename($file) . ':' . ($index + 2) . ' must print the theme stylesheet right after tokens.css, found: ' . $next,
                );
                if ($next === '{$themeStylesheet}') {
                    self::assertStringContainsString('$themeStylesheet = ThemeAssets::link($theme);', $source, basename($file));
                }
            }
        }
        self::assertGreaterThanOrEqual(18, $checked);
    }

    public function testALightOrDarkOnlyThemeSaysSoForThemeJs(): void
    {
        self::assertStringNotContainsString('data-theme-modes', ThemeSwitches::attributes(new ThemePresentation()));
        self::assertStringContainsString(' data-theme-modes="dark"', ThemeSwitches::attributes(new ThemePresentation(modes: ['dark'])));
        self::assertStringContainsString(' data-theme-modes="light"', ThemeSwitches::attributes(new ThemePresentation(modes: ['light'])));
        self::assertStringNotContainsString('data-theme-modes', ThemeSwitches::attributes(new ThemePresentation(modes: ['light', 'dark'])));
    }
}
