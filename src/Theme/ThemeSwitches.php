<?php

declare(strict_types=1);
namespace ChitChat\Theme;

use InvalidArgumentException;

/**
 * A theme's presentation switches (#462, spec 1c), applied as data-* attributes on
 * <html>: `presence_style`, `warm_glow` (Lantern's warm halos: behind the sign-in
 * lockup, the empty states and the status pages), `sign_in_illustration` and
 * `panel_shadows` (elevation only). The stylesheets act only on the values that differ
 * from Lantern's, so a page without a theme carries no attribute at all and renders
 * exactly as before.
 */
final class ThemeSwitches
{
    public const PRESENCE_STYLES = ['ring', 'lamp'];

    public function __construct(
        public readonly string $presenceStyle = 'ring',
        public readonly bool $warmGlow = true,
        public readonly bool $signInIllustration = true,
        public readonly bool $panelShadows = true,
    ) {
        if (!in_array($presenceStyle, self::PRESENCE_STYLES, true)) {
            throw new InvalidArgumentException('Unknown presence style.');
        }
    }

    /**
     * The attributes for the <html> element, each with a leading space, or '' without a
     * theme. Every value is one of a fixed set, never text from the theme package.
     */
    public static function attributes(?ThemePresentation $theme): string
    {
        if ($theme === null) {
            return '';
        }
        $switches = $theme->switches;

        return ' data-presence-style="' . ($switches->presenceStyle === 'lamp' ? 'lamp' : 'ring') . '"'
            . ' data-warm-glow="' . ($switches->warmGlow ? 'true' : 'false') . '"'
            . ' data-sign-in-illustration="' . ($switches->signInIllustration ? 'true' : 'false') . '"'
            . ' data-panel-shadows="' . ($switches->panelShadows ? 'true' : 'false') . '"'
            // A light- or dark-only theme: theme.js applies that mode before paint (#462 PR 4).
            . (count($theme->modes) === 1 ? ' data-theme-modes="' . ($theme->modes[0] === 'light' ? 'light' : 'dark') . '"' : '');
    }
}
