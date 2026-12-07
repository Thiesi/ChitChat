<?php

declare(strict_types=1);
namespace ChitChat\Theme\Package;

/**
 * One reason a theme package was refused: the manifest key it refers to (for example
 * `colors.dark.text-muted` or `fonts[1].files[0].weight`, or `archive: images/x.png` for a
 * file) and a sentence for the admin.
 */
final class ThemeProblem
{
    public function __construct(
        public readonly string $key,
        public readonly string $message,
    ) {
    }

    public function __toString(): string
    {
        return $this->key . ': ' . $this->message;
    }
}
