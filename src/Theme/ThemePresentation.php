<?php

declare(strict_types=1);
namespace ChitChat\Theme;

use ChitChat\Config;
use ChitChat\Database;
use ChitChat\Theme\Storage\ThemeRepository;
use Throwable;

/**
 * What an installation theme (#462) changes in the pages ChitChat renders: its
 * presentation switches, its modes, its stylesheet revision, and optionally a parent-site bar,
 * a footer line and a line above the sign-in lockup (View\ThemeChrome renders those three).
 *
 * current() is the one place that reads the stored theme (#462 PR 4). Nothing else may
 * produce a theme: no setting, environment variable, request parameter or test switch.
 * Presentation specs that need a theme inject it into the page they test.
 */
final class ThemePresentation
{
    /** The theme read for this request: the theme or null once $read is set. */
    private static ?self $current = null;
    private static bool $read = false;

    /**
     * @param non-empty-list<'light'|'dark'> $modes the modes the theme supports; one mode means it is light or dark only
     * @param ?string $revision the stored theme's revision, for its stylesheet; null for a theme that isn't stored
     * @param ?string $name the theme's name, which takes Lantern's place in Appearance; text from the package, so escape it
     */
    public function __construct(
        public readonly ThemeSwitches $switches = new ThemeSwitches(),
        public readonly ?ThemeHeader $header = null,
        public readonly ?ThemeFooter $footer = null,
        public readonly ?string $signInEyebrow = null,
        public readonly array $modes = ['light', 'dark'],
        public readonly ?string $revision = null,
        public readonly ?string $name = null,
    ) {
    }

    /**
     * The installation's theme, or null for Lantern. It is read once per request. It never
     * throws: a page that can't read the theme (an error page, a database outage, a damaged
     * row) renders Lantern, and the failure is logged once, without theme content.
     */
    public static function current(Config $config): ?self
    {
        if (self::$read) {
            return self::$current;
        }
        self::$read = true;
        try {
            self::$current = (new ThemeRepository(Database::connect($config)))->active()?->presentation();
        } catch (Throwable $exception) {
            self::$current = null;
            self::logUnreadable($exception);
        }

        return self::$current;
    }

    /** The one log line for a theme that can't be read: the exception's class, never theme content. */
    public static function logUnreadable(Throwable $exception): void
    {
        error_log('The installation theme could not be read (' . $exception::class . '); pages show the built-in look.');
    }

    /** For tests that change the stored theme within one PHP process. */
    public static function forgetCurrent(): void
    {
        self::$read = false;
        self::$current = null;
    }
}
