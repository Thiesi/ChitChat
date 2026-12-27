<?php

declare(strict_types=1);
namespace ChitChat\Theme;

/**
 * The parent-site bar a theme adds (#462, spec 5): the parent's mark (an image ChitChat
 * serves itself, so a path on this site), its alt text and address, optionally one
 * outlined link at the end, and optionally a frame that lines both up with the parent
 * site's own header.
 */
final class ThemeHeader
{
    public function __construct(
        public readonly string $mark,
        public readonly string $alt,
        public readonly string $href,
        public readonly ?ThemeLink $link = null,
        public readonly ?ThemeHeaderFrame $frame = null,
    ) {
    }
}
