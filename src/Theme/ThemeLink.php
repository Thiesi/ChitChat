<?php

declare(strict_types=1);
namespace ChitChat\Theme;

/**
 * A link a theme adds (#462): its words, address and, for the footer's extra links, its
 * language. Values come from an operator's package; the View helpers escape them and drop
 * an address that isn't https, whatever the package validator already checked.
 */
final class ThemeLink
{
    public function __construct(
        public readonly string $label,
        public readonly string $href,
        public readonly ?string $lang = null,
    ) {
    }
}
