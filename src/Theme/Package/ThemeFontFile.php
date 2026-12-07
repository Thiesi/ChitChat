<?php

declare(strict_types=1);
namespace ChitChat\Theme\Package;

/** One WOFF2 file of a theme font, covering one weight or a variable range (#462). */
final class ThemeFontFile
{
    public function __construct(
        public readonly string $path,
        public readonly int $minWeight,
        public readonly int $maxWeight,
        public readonly string $bytes,
    ) {
    }

    public function covers(int $weight): bool
    {
        return $weight >= $this->minWeight && $weight <= $this->maxWeight;
    }
}
