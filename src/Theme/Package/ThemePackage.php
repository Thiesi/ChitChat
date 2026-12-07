<?php

declare(strict_types=1);
namespace ChitChat\Theme\Package;

use ChitChat\Theme\ThemeFooter;
use ChitChat\Theme\ThemeHeader;
use ChitChat\Theme\ThemeSwitches;

/**
 * A validated theme package (#462): every value parsed into its type, the font and licence
 * bytes, and the re-encoded mark. Nothing here is raw package text except the escaped-on-output
 * strings (name, labels and the like). PR 4 stores it; until then nothing produces a theme for
 * the pages (ThemePresentation::current() stays null).
 *
 * `header->mark` is the mark's path inside the package; PR 4 replaces it with the served
 * address.
 */
final class ThemePackage
{
    /**
     * @param non-empty-list<string> $modes 'light' and/or 'dark'
     * @param array<string, array<string, string>> $colors mode => role => '#rrggbb' (accent-stripe may be absent)
     * @param array<string, ThemeTypeRole> $type 'body' | 'display' | 'control' | 'machine'
     * @param list<ThemeFont> $fonts
     * @param array<string, float|string> $shape radius base => rem, or 'pill' for radius-pill
     */
    public function __construct(
        public readonly string $name,
        public readonly string $version,
        public readonly ?string $about,
        public readonly array $modes,
        public readonly array $colors,
        public readonly array $type,
        public readonly array $fonts,
        public readonly array $shape,
        public readonly ThemeSwitches $switches,
        public readonly ?ThemeHeader $header,
        public readonly ?string $markPng,
        public readonly ?ThemeFooter $footer,
        public readonly ?string $signInEyebrow,
    ) {
    }
}
