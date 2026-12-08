<?php

declare(strict_types=1);
namespace ChitChat\Theme\Package;

use ZipArchive;

/**
 * Reads a theme package ZIP (#462, spec section 3, "Archive") into a map of file name to
 * bytes, refusing anything that isn't a small, flat set of regular files:
 *
 * - at most 4 MB and 16 entries;
 * - names from [a-z0-9._-], either `theme.json` at the root or one level inside fonts/,
 *   images/ or licenses/ (directory entries for those three are tolerated); no `..`, no
 *   absolute paths, no hidden files, and no two names that differ only in case;
 * - only stored or deflated entries, none encrypted, none a symlink or other special file;
 * - each file within its own cap (by extension) and all of them within 8 MB uncompressed.
 *
 * Sizes from the ZIP directory are only used to refuse early. Every entry is read through a
 * stream capped at its limit + 1 byte, so a wrong declared size can't get past a cap, and the
 * bytes read must match the declared size and CRC.
 */
final class ThemeArchive
{
    // \z, not $: $ also matches before a trailing newline.
    private const NAME = '/^(?:theme\.json|(fonts|images|licenses)\/([a-z0-9][a-z0-9._-]*))\z/';
    private const FOLDER_ENTRY = '/^(fonts|images|licenses)\/\z/';
    /** Unix file-type bits in the high half of the external attributes. */
    private const TYPE_MASK = 0o170000;
    private const REGULAR = 0o100000;
    private const DIRECTORY = 0o040000;

    /**
     * @param list<ThemeProblem> $problems collects every problem found
     * @return array<string, string> file name => bytes; empty when the archive itself is unusable
     */
    public static function read(string $zipBytes, array &$problems): array
    {
        if (strlen($zipBytes) > ThemePackageLimits::ARCHIVE_BYTES) {
            $problems[] = new ThemeProblem('archive', 'must be at most 4 MB');

            return [];
        }
        $path = tempnam(sys_get_temp_dir(), 'chitchat-theme-');
        if ($path === false) {
            throw new \RuntimeException('Unable to buffer the theme package.');
        }
        if (file_put_contents($path, $zipBytes) !== strlen($zipBytes)) {
            @unlink($path);
            throw new \RuntimeException('Unable to buffer the theme package.');
        }
        $zip = new ZipArchive();
        try {
            if ($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
                $problems[] = new ThemeProblem('archive', 'is not a readable ZIP file');

                return [];
            }
            try {
                return self::entries($zip, $problems);
            } finally {
                $zip->close();
            }
        } finally {
            @unlink($path);
        }
    }

    /**
     * @param list<ThemeProblem> $problems
     * @return array<string, string>
     */
    private static function entries(ZipArchive $zip, array &$problems): array
    {
        if ($zip->numFiles > ThemePackageLimits::ARCHIVE_ENTRIES) {
            $problems[] = new ThemeProblem('archive', 'must have at most ' . ThemePackageLimits::ARCHIVE_ENTRIES . ' entries');

            return [];
        }
        $accepted = [];
        $seen = [];
        $total = 0;
        for ($index = 0; $index < $zip->numFiles; ++$index) {
            $stat = $zip->statIndex($index, ZipArchive::FL_UNCHANGED);
            if ($stat === false) {
                $problems[] = new ThemeProblem('archive', 'has an unreadable entry');
                continue;
            }
            $name = (string) $stat['name'];
            $key = 'archive: ' . self::printable($name);
            $folded = strtolower($name);
            if (isset($seen[$folded])) {
                $problems[] = new ThemeProblem($key, 'appears more than once');
                continue;
            }
            $seen[$folded] = true;

            $opsys = 0;
            $attributes = 0;
            $zip->getExternalAttributesIndex($index, $opsys, $attributes, ZipArchive::FL_UNCHANGED);
            $type = $opsys === ZipArchive::OPSYS_UNIX ? ($attributes >> 16) & self::TYPE_MASK : 0;

            if (preg_match(self::FOLDER_ENTRY, $name) === 1) {
                if ($type !== 0 && $type !== self::DIRECTORY) {
                    $problems[] = new ThemeProblem($key, 'must be a folder');
                }
                continue;
            }
            if (preg_match(self::NAME, $name, $match) !== 1 || str_contains($name, '..')) {
                $problems[] = new ThemeProblem($key, 'is not allowed: use theme.json at the top, and lower-case names one level inside fonts/, images/ or licenses/');
                continue;
            }
            if (strlen($name) > ThemePackageLimits::ENTRY_NAME_LENGTH) {
                $problems[] = new ThemeProblem($key, 'must be at most ' . ThemePackageLimits::ENTRY_NAME_LENGTH . ' characters long, folder included');
                continue;
            }
            if ($type !== 0 && $type !== self::REGULAR) {
                $problems[] = new ThemeProblem($key, 'must be a regular file, not a link or other special file');
                continue;
            }
            if (!in_array($stat['comp_method'], [ZipArchive::CM_STORE, ZipArchive::CM_DEFLATE], true)) {
                $problems[] = new ThemeProblem($key, 'uses an unsupported compression method');
                continue;
            }
            if ($stat['encryption_method'] !== ZipArchive::EM_NONE) {
                $problems[] = new ThemeProblem($key, 'must not be encrypted');
                continue;
            }
            $cap = self::cap($name, $match[1] ?? '');
            if ($cap === null) {
                $problems[] = new ThemeProblem($key, 'has a file type that isn\'t allowed there (fonts: .woff2 and .txt, images: .png and .webp, licenses: .txt)');
                continue;
            }
            if ($stat['size'] > $cap) {
                $problems[] = new ThemeProblem($key, 'must be at most ' . self::kilobytes($cap));
                continue;
            }
            $bytes = self::readCapped($zip, $index, $cap);
            if ($bytes === null) {
                $problems[] = new ThemeProblem($key, 'must be at most ' . self::kilobytes($cap));
                continue;
            }
            if (strlen($bytes) !== $stat['size'] || crc32($bytes) !== $stat['crc']) {
                $problems[] = new ThemeProblem($key, 'is damaged');
                continue;
            }
            $total += strlen($bytes);
            if ($total > ThemePackageLimits::ARCHIVE_UNCOMPRESSED_BYTES) {
                $problems[] = new ThemeProblem('archive', 'must unpack to at most 8 MB');

                return [];
            }
            $accepted[$name] = $bytes;
        }

        return $accepted;
    }

    /** The size cap for a file name, or null when its type isn't allowed in its folder. */
    private static function cap(string $name, string $folder): ?int
    {
        if ($name === 'theme.json') {
            return ThemePackageLimits::MANIFEST_BYTES;
        }
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        if (!in_array($folder, ThemePackageLimits::EXTENSION_FOLDERS[$extension] ?? [], true)) {
            return null;
        }

        return match ($extension) {
            'woff2' => ThemePackageLimits::FONT_FILE_BYTES,
            'txt' => ThemePackageLimits::LICENSE_BYTES,
            default => ThemePackageLimits::MARK_BYTES,
        };
    }

    /** At most $cap bytes of an entry, or null if it holds more. */
    private static function readCapped(ZipArchive $zip, int $index, int $cap): ?string
    {
        $stream = $zip->getStreamIndex($index, ZipArchive::FL_UNCHANGED);
        if ($stream === false) {
            return '';
        }
        try {
            $bytes = '';
            while (!feof($stream) && strlen($bytes) <= $cap) {
                $chunk = fread($stream, max(1, min(65536, $cap + 1 - strlen($bytes))));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $bytes .= $chunk;
            }
        } finally {
            fclose($stream);
        }

        return strlen($bytes) > $cap ? null : $bytes;
    }

    private static function kilobytes(int $bytes): string
    {
        return $bytes >= 1024 * 1024 ? ($bytes / (1024 * 1024)) . ' MB' : ($bytes / 1024) . ' KB';
    }

    /** A file name as it can be shown in a message: invalid bytes and controls replaced. */
    private static function printable(string $name): string
    {
        $clean = mb_convert_encoding($name, 'UTF-8', 'UTF-8');

        return mb_substr((string) preg_replace('/[\p{Cc}\p{Cf}]/u', '?', $clean), 0, 80);
    }
}
