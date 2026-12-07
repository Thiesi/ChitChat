<?php

declare(strict_types=1);
namespace ChitChat\Theme;

/**
 * The addresses an installation theme is served from (#462 PR 4), all keyed by its revision,
 * and the stylesheet link every page prints right after tokens.css. Each address carries only
 * the revision and file numbers, never a name from the theme package.
 *
 * The stylesheet is a PHP endpoint, not /installation-theme.css, so no web-server rewrite is
 * needed (agreed on #462).
 */
final class ThemeAssets
{
    private function __construct()
    {
    }

    /** The <link> for the theme's stylesheet, or '' without a theme. */
    public static function link(?ThemePresentation $theme): string
    {
        $revision = $theme?->revision;

        return $revision === null || preg_match('/^[0-9a-f]{64}\z/', $revision) !== 1
            ? ''
            : '<link rel="stylesheet" href="' . self::stylesheetUrl($revision) . '">';
    }

    public static function stylesheetUrl(string $revision): string
    {
        return '/installation-theme-css.php?revision=' . $revision;
    }

    public static function fontUrl(string $revision, int $file): string
    {
        return '/installation-theme-font.php?revision=' . $revision . '&file=' . $file;
    }

    public static function markUrl(string $revision): string
    {
        return '/installation-theme-mark.php?revision=' . $revision;
    }

    public static function licenseUrl(string $revision, int $font): string
    {
        return '/installation-theme-license.php?revision=' . $revision . '&font=' . $font;
    }
}
