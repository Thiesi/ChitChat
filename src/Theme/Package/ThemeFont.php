<?php

declare(strict_types=1);
namespace ChitChat\Theme\Package;

/**
 * A font a theme ships (#462, spec section 2). `family` is only shown to admins: the generated
 * stylesheet (PR 4) uses ChitChat's own family names, never this text.
 */
final class ThemeFont
{
    /** @param non-empty-list<ThemeFontFile> $files */
    public function __construct(
        public readonly string $id,
        public readonly string $family,
        public readonly string $fallback,
        public readonly array $files,
        public readonly string $licensePath,
        public readonly string $license,
    ) {
    }

    public function covers(int $weight): bool
    {
        foreach ($this->files as $file) {
            if ($file->covers($weight)) {
                return true;
            }
        }

        return false;
    }
}
