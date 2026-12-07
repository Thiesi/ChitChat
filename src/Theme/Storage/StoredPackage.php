<?php

declare(strict_types=1);
namespace ChitChat\Theme\Storage;

use JsonException;

/**
 * What one installation theme stores: the re-serialised manifest, its files and the mark.
 * The revision addresses the content: the same package always gets the same revision.
 */
final class StoredPackage
{
    public readonly string $revision;

    /**
     * @param array<string, mixed> $manifest the package format, from validated values only
     * @param list<StoredFile> $files
     */
    public function __construct(
        public readonly array $manifest,
        public readonly array $files,
        public readonly ?string $markPng,
    ) {
        $this->revision = hash('sha256', self::canonical($manifest, $files, $markPng));
    }

    /**
     * The manifest as JSON: the stored form, the downloaded theme.json, and the revision's input.
     *
     * @param array<mixed> $manifest
     */
    public static function json(array $manifest, bool $pretty = false): string
    {
        try {
            return json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                | JSON_PRESERVE_ZERO_FRACTION | ($pretty ? JSON_PRETTY_PRINT : 0));
        } catch (JsonException $exception) {
            throw new \RuntimeException('The theme manifest could not be serialised.', 0, $exception);
        }
    }

    /** The total stored size: what the repository holds to the package's uncompressed cap. */
    public function bytes(): int
    {
        return strlen(self::json($this->manifest)) + strlen($this->markPng ?? '')
            + array_sum(array_map(static fn (StoredFile $file): int => strlen($file->bytes), $this->files));
    }

    /**
     * @param array<string, mixed> $manifest
     * @param list<StoredFile> $files
     */
    private static function canonical(array $manifest, array $files, ?string $markPng): string
    {
        $lines = ['chitchat-installation-theme 1', self::json($manifest)];
        foreach ($files as $file) {
            $lines[] = $file->kind . ' ' . $file->ordinal . ' ' . $file->path . ' ' . hash('sha256', $file->bytes);
        }
        $lines[] = 'mark ' . ($markPng === null ? '-' : hash('sha256', $markPng));

        return implode("\n", $lines);
    }
}
