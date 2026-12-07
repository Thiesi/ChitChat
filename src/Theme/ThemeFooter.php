<?php

declare(strict_types=1);
namespace ChitChat\Theme;

/**
 * The footer line a theme adds before ChitChat's own (#462, spec 5):
 * "{lead} {parent} · {note}", then its extra links, each with its language.
 */
final class ThemeFooter
{
    /** @param list<ThemeLink> $links */
    public function __construct(
        public readonly string $lead,
        public readonly ThemeLink $parent,
        public readonly ?string $note = null,
        public readonly array $links = [],
    ) {
    }
}
