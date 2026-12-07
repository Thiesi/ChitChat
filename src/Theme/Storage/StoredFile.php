<?php

declare(strict_types=1);
namespace ChitChat\Theme\Storage;

/** One stored font or licence file of an installation theme, numbered in manifest order. */
final class StoredFile
{
    /** @param 'font'|'license' $kind */
    public function __construct(
        public readonly string $kind,
        public readonly int $ordinal,
        public readonly string $path,
        public readonly ?int $minWeight,
        public readonly ?int $maxWeight,
        public readonly string $bytes,
    ) {
    }
}
