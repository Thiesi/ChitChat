<?php

declare(strict_types=1);
namespace ChitChat\Theme\Storage;

/**
 * One stored font or licence file of an installation theme. Each file is stored once and
 * numbered by first use in the manifest, so fonts can share a licence or a font file; the
 * weights a font uses a file for are in the manifest.
 */
final class StoredFile
{
    /** @param 'font'|'license' $kind */
    public function __construct(
        public readonly string $kind,
        public readonly int $ordinal,
        public readonly string $path,
        public readonly string $bytes,
    ) {
    }
}
