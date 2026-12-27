<?php

declare(strict_types=1);
namespace ChitChat\Theme;

/**
 * Where a theme's bar puts its mark and link, so they sit as in the parent site's own header:
 * a centred frame of the parent's width with its side padding, the space above (and below)
 * the mark, and optionally a smaller mark in narrow windows. All in CSS pixels, whole numbers
 * within ThemePackageLimits' ranges: the parent site's header is measured in pixels too.
 *
 * Without a frame the bar keeps ChitChat's own layout.
 */
final class ThemeHeaderFrame
{
    /**
     * @param int $width the frame's width, its side padding included
     * @param int $padding the frame's side padding
     * @param int $top the space above the mark, and below it
     * @param ?int $narrowMaxWidth windows up to this width show the mark at $narrowMarkHeight; null with it
     * @param ?int $narrowMarkHeight the mark's height in those windows
     */
    public function __construct(
        public readonly int $width,
        public readonly int $padding,
        public readonly int $top,
        public readonly ?int $narrowMaxWidth = null,
        public readonly ?int $narrowMarkHeight = null,
    ) {
    }
}
