<?php

declare(strict_types=1);
namespace ChitChat\Theme\Package;

use GdImage;

/**
 * The parent-site mark (#462, spec section 3): a PNG or WebP, at least 96 px tall, at most
 * 1200 × 400 and at most 6:1, never animated. Format, size and animation are read from the
 * file's own header and chunks **before** GD decodes anything, so a small file that declares
 * a huge canvas can't exhaust memory. Then it is decoded and re-encoded as a PNG at its own
 * size, like the installation icon, so ChitChat never serves the uploaded bytes.
 */
final class ThemeMark
{
    /**
     * The re-encoded PNG, or a problem message.
     *
     * @return array{0: ?string, 1: ?string} [png, problem]
     */
    public static function reencode(string $bytes): array
    {
        $format = match (true) {
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => 'png',
            strlen($bytes) >= 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'webp',
            default => null,
        };
        if ($format === null) {
            return [null, 'must be a PNG or WebP image'];
        }
        $animated = $format === 'png' ? self::pngAnimated($bytes) : self::webpAnimated($bytes);
        if ($animated === null) {
            return [null, 'could not be read'];
        }
        if ($animated) {
            return [null, 'must not be animated'];
        }
        $header = @getimagesizefromstring($bytes);
        $expected = $format === 'png' ? IMAGETYPE_PNG : IMAGETYPE_WEBP;
        if (!is_array($header) || $header[2] !== $expected) {
            return [null, 'could not be read'];
        }
        [$width, $height] = [$header[0], $header[1]];
        if ($height < ThemePackageLimits::MARK_MIN_HEIGHT) {
            return [null, 'must be at least ' . ThemePackageLimits::MARK_MIN_HEIGHT . ' pixels tall'];
        }
        if ($width > ThemePackageLimits::MARK_MAX_WIDTH || $height > ThemePackageLimits::MARK_MAX_HEIGHT) {
            return [null, 'must be at most ' . ThemePackageLimits::MARK_MAX_WIDTH . ' × ' . ThemePackageLimits::MARK_MAX_HEIGHT . ' pixels'];
        }
        if ($width < 1 || $width > $height * ThemePackageLimits::MARK_MAX_ASPECT) {
            return [null, 'must be at most ' . ThemePackageLimits::MARK_MAX_ASPECT . ' times as wide as it is tall'];
        }

        $image = @imagecreatefromstring($bytes);
        if (!$image instanceof GdImage || imagesx($image) !== $width || imagesy($image) !== $height) {
            return [null, 'could not be decoded'];
        }
        try {
            imagealphablending($image, false);
            imagesavealpha($image, true);
            ob_start();
            $ok = imagepng($image, null, 9);
            $png = (string) ob_get_clean();
        } finally {
            imagedestroy($image);
        }

        return $ok && $png !== '' ? [$png, null] : [null, 'could not be re-encoded'];
    }

    /**
     * APNG: an acTL chunk before the first IDAT. Null when the chunk structure is damaged,
     * including when the first chunk isn't a 13-byte IHDR (not left to libpng).
     */
    private static function pngAnimated(string $bytes): ?bool
    {
        $offset = 8;
        $size = strlen($bytes);
        if ($size < 33 || substr($bytes, 12, 4) !== 'IHDR' || substr($bytes, 8, 4) !== pack('N', 13)) {
            return null;
        }
        while ($offset + 8 <= $size) {
            /** @var array{length: int} $chunk */
            $chunk = unpack('Nlength', $bytes, $offset);
            $type = substr($bytes, $offset + 4, 4);
            if ($type === 'acTL') {
                return true;
            }
            if ($type === 'IDAT' || $type === 'IEND') {
                return false;
            }
            $next = $offset + 12 + $chunk['length'];
            if ($chunk['length'] > $size || $next > $size) {
                return null;
            }
            $offset = $next;
        }

        return null;
    }

    /**
     * Animated WebP: the VP8X animation flag, or an ANIM or ANMF chunk. Null when the RIFF
     * structure is damaged.
     */
    private static function webpAnimated(string $bytes): ?bool
    {
        $offset = 12;
        $size = strlen($bytes);
        while ($offset + 8 <= $size) {
            $type = substr($bytes, $offset, 4);
            /** @var array{length: int} $chunk */
            $chunk = unpack('Vlength', $bytes, $offset + 4);
            if ($type === 'ANIM' || $type === 'ANMF') {
                return true;
            }
            if ($type === 'VP8X') {
                if ($offset + 9 > $size) {
                    return null;
                }
                if ((ord($bytes[$offset + 8]) & 0x02) !== 0) {
                    return true;
                }
            }
            // Chunks are padded to an even length.
            $next = $offset + 8 + $chunk['length'] + ($chunk['length'] & 1);
            if ($chunk['length'] > $size || $next > $size + 1) {
                return null;
            }
            $offset = $next;
        }

        return $offset >= $size - 1 ? false : null;
    }
}
