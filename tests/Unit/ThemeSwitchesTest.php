<?php

declare(strict_types=1);
namespace ChitChat\Tests\Unit;

use ChitChat\Config;
use ChitChat\Theme\ThemePresentation;
use ChitChat\Theme\ThemeSwitches;
use ChitChat\View\NativeAuthPage;
use ChitChat\View\StatusPage;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** #462 PR 2: a theme's presentation switches on <html>, and no theme until one can be uploaded. */
final class ThemeSwitchesTest extends TestCase
{
    public function testThereIsNoThemeYetSoEveryPageIsLantern(): void
    {
        self::assertNull(ThemePresentation::current(Config::fromEnvironment()));
        self::assertSame('', ThemeSwitches::attributes(null));
    }

    public function testAThemeWritesAllFourSwitchesFromAFixedSet(): void
    {
        $lantern = new ThemePresentation(new ThemeSwitches());
        self::assertSame(
            ' data-presence-style="ring" data-warm-glow="true" data-sign-in-illustration="true" data-panel-shadows="true"',
            ThemeSwitches::attributes($lantern),
        );
        $flat = new ThemePresentation(new ThemeSwitches('lamp', false, false, false));
        self::assertSame(
            ' data-presence-style="lamp" data-warm-glow="false" data-sign-in-illustration="false" data-panel-shadows="false"',
            ThemeSwitches::attributes($flat),
        );
    }

    public function testAnUnknownPresenceStyleIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ThemeSwitches('halo" onload="x');
    }

    public function testTheViewsWithoutConfigTakeTheThemeFromTheirCaller(): void
    {
        $flat = new ThemePresentation(new ThemeSwitches('lamp', false, false, false));
        self::assertStringContainsString('<html lang="en">', StatusPage::render(404, 'Garden Chat'));
        self::assertStringContainsString('<html lang="en" data-presence-style="lamp" ', StatusPage::render(404, 'Garden Chat', '/', $flat));
        self::assertStringContainsString('<html lang="en">', NativeAuthPage::render(['phase' => 'disabled']));
        self::assertStringContainsString('<html lang="en" data-presence-style="lamp" ', NativeAuthPage::render(['phase' => 'disabled'], null, $flat));
    }

    /**
     * Every page ChitChat renders carries the switches, so a theme applies everywhere: a new
     * page that writes a bare <html> fails here.
     */
    public function testEveryPageTemplateWritesTheSwitches(): void
    {
        $root = dirname(__DIR__, 2);
        $files = array_merge(glob($root . '/public/*.php') ?: [], glob($root . '/src/View/*.php') ?: []);
        $checked = 0;
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            $count = preg_match_all('/<html\b[^\r\n]*/', $source, $tags);
            if ($count === 0) {
                continue;
            }
            foreach ($tags[0] as $tag) {
                $checked++;
                self::assertMatchesRegularExpression(
                    '/^<html lang="en"(<\?= \\\\ChitChat\\\\Theme\\\\ThemeSwitches::attributes\(\\\\ChitChat\\\\Theme\\\\ThemePresentation::current\(\$config\)\) \?>|\{\$themeAttributes\})>$/',
                    $tag,
                    basename($file) . ' writes <html> without the theme switches',
                );
            }
        }
        self::assertSame(18, $checked);
    }
}
