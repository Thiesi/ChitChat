<?php

declare(strict_types=1);
namespace ChitChat\Theme;

use ChitChat\Config;

/**
 * What an installation theme (#462) changes in the pages ChitChat renders: its
 * presentation switches, and optionally a parent-site bar, a footer line and a line above
 * the sign-in lockup (View\ThemeChrome renders those three).
 *
 * There is no theme until an operator can upload one (#462 PR 4): current() is the one
 * place that will read it, and until then it always answers null, so every page renders
 * Lantern exactly as before. Nothing else may produce a theme: no setting, environment
 * variable, request parameter or test switch. Presentation specs that need a theme inject
 * it into the page they test.
 */
final class ThemePresentation
{
    public function __construct(
        public readonly ThemeSwitches $switches = new ThemeSwitches(),
        public readonly ?ThemeHeader $header = null,
        public readonly ?ThemeFooter $footer = null,
        public readonly ?string $signInEyebrow = null,
    ) {
    }

    /**
     * The installation's theme, or null for Lantern. It must never throw: a page that
     * can't read the theme (an error page, say) renders Lantern.
     */
    public static function current(Config $config): ?self // @phpstan-ignore return.unusedType (null until PR 4 reads the stored theme)
    {
        return null;
    }
}
