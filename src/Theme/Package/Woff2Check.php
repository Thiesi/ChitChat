<?php

declare(strict_types=1);
namespace ChitChat\Theme\Package;

/**
 * Checks that a file is a WOFF2 font (#462, spec section 3): the `wOF2` signature, a header
 * whose length is the file's, and a table directory that parses completely inside the file.
 * Nothing is decompressed and the font is not interpreted further: fonts are served as stored,
 * with the response hardening of spec section 4. Every read is bounds-checked.
 *
 * Format: https://www.w3.org/TR/WOFF2/ (sections 4.1 header, 4.2 table directory).
 */
final class Woff2Check
{
    private const HEADER_BYTES = 48;
    /** TrueType and CFF outlines; collections ('ttcf') are refused, a theme needs single fonts. */
    private const FLAVORS = ["\x00\x01\x00\x00", 'OTTO'];
    /** Known-tag indexes for glyf and loca, whose transform versions are inverted (4.2). */
    private const GLYF = 10;
    private const LOCA = 11;
    private const ARBITRARY_TAG = 63;

    /** A problem message, or null for a well-formed WOFF2 file. */
    public static function problem(string $bytes): ?string
    {
        $size = strlen($bytes);
        if ($size < self::HEADER_BYTES || substr($bytes, 0, 4) !== 'wOF2') {
            return 'is not a WOFF2 font';
        }
        if (!in_array(substr($bytes, 4, 4), self::FLAVORS, true)) {
            return 'is not a single TrueType or OpenType font';
        }
        /** @var array{length: int, numTables: int, reserved: int, totalCompressedSize: int, metaOffset: int, metaLength: int, privOffset: int, privLength: int} $header */
        $header = unpack('Nlength/nnumTables/nreserved/NtotalSfntSize/NtotalCompressedSize/nmajor/nminor/NmetaOffset/NmetaLength/NmetaOrigLength/NprivOffset/NprivLength', $bytes, 8);
        if ($header['length'] !== $size || $header['reserved'] !== 0 || $header['numTables'] === 0) {
            return 'has a damaged WOFF2 header';
        }

        $offset = self::HEADER_BYTES;
        for ($table = 0; $table < $header['numTables']; ++$table) {
            if ($offset >= $size) {
                return 'has a damaged WOFF2 table directory';
            }
            $flags = ord($bytes[$offset++]);
            $tag = $flags & 0x3F;
            $transform = $flags >> 6;
            if ($tag === self::ARBITRARY_TAG) {
                if ($offset + 4 > $size) {
                    return 'has a damaged WOFF2 table directory';
                }
                $offset += 4;
            }
            if (self::base128($bytes, $offset) === null) {
                return 'has a damaged WOFF2 table directory';
            }
            // glyf and loca: version 0 is transformed and carries a transformLength; 3 is not.
            // Every other table: version 0 is untransformed; any other version carries one.
            $transformed = in_array($tag, [self::GLYF, self::LOCA], true) ? $transform !== 3 : $transform !== 0;
            if ($transformed && self::base128($bytes, $offset) === null) {
                return 'has a damaged WOFF2 table directory';
            }
        }

        // The compressed font data follows the directory and must lie inside the file, as must
        // the optional metadata and private blocks.
        if ($header['totalCompressedSize'] === 0 || $offset + $header['totalCompressedSize'] > $size) {
            return 'has a damaged WOFF2 table directory';
        }
        foreach ([['metaOffset', 'metaLength'], ['privOffset', 'privLength']] as [$start, $length]) {
            if ($header[$length] > 0 && ($header[$start] < $offset || $header[$start] + $header[$length] > $size)) {
                return 'has a damaged WOFF2 table directory';
            }
        }

        return null;
    }

    /**
     * A UIntBase128 (4.1): at most 5 bytes, no leading zero byte, no value above 2^32 - 1.
     * Advances $offset past it; null when malformed or past the end.
     *
     * @phpstan-impure
     */
    private static function base128(string $bytes, int &$offset): ?int
    {
        $value = 0;
        for ($i = 0; $i < 5; ++$i) {
            if ($offset >= strlen($bytes)) {
                return null;
            }
            $byte = ord($bytes[$offset++]);
            if ($i === 0 && $byte === 0x80) {
                return null;
            }
            if ($value & 0xFE000000) {
                return null;
            }
            $value = ($value << 7) | ($byte & 0x7F);
            if (($byte & 0x80) === 0) {
                return $value;
            }
        }

        return null;
    }
}
