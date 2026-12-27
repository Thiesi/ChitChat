<?php

declare(strict_types=1);
namespace ChitChat\Theme\Package;

/**
 * Every limit the theme package validator enforces (#462, spec sections 2 and 3), in one place
 * so a review can check them against the spec without reading the parser.
 */
final class ThemePackageLimits
{
    public const FORMAT = 1;

    // The archive.
    public const ARCHIVE_BYTES = 4 * 1024 * 1024;
    public const ARCHIVE_ENTRIES = 16;
    /** The sum of every entry's uncompressed size: the caps below allow at most this in practice. */
    public const ARCHIVE_UNCOMPRESSED_BYTES = 8 * 1024 * 1024;
    public const MANIFEST_BYTES = 64 * 1024;
    public const FONT_FILE_BYTES = 1024 * 1024;
    public const LICENSE_BYTES = 100 * 1024;
    public const MARK_BYTES = 2 * 1024 * 1024;
    /** The folders a file may sit in, one level deep. theme.json is the only file at the root. */
    public const FOLDERS = ['fonts', 'images', 'licenses'];
    /** Where each kind of file may sit, by its extension. */
    public const EXTENSION_FOLDERS = [
        'woff2' => ['fonts'],
        'txt' => ['fonts', 'licenses'],
        'png' => ['images'],
        'webp' => ['images'],
    ];
    /** JSON nesting: the deepest real path is fonts[].files[].weight[] (5). */
    public const MANIFEST_DEPTH = 8;
    /** Archive entry names, in bytes (they are lower-case ASCII), folder included: the stored path's cap. */
    public const ENTRY_NAME_LENGTH = 120;

    // Text, in code points after NFC normalisation and trimming.
    public const NAME_LENGTH = 40;
    public const VERSION_LENGTH = 20;
    public const ABOUT_LENGTH = 300;
    public const LABEL_LENGTH = 60;
    /** The header link sits beside the mark on a 320 px phone (the visual lead's cap, #473). */
    public const HEADER_LINK_LABEL_LENGTH = 24;
    public const NOTE_LENGTH = 80;
    public const EYEBROW_LENGTH = 80;
    public const FAMILY_LENGTH = 60;
    public const URL_LENGTH = 2048;
    public const FOOTER_LINKS = 8;
    /** A refusal lists at most this many problems, then "and N more". */
    public const PROBLEMS = 50;

    // Fonts.
    public const FONTS = 3;
    public const FONT_FILES = 6;
    public const WEIGHT_MIN = 100;
    public const WEIGHT_MAX = 900;
    public const WEIGHT_STEP = 100;
    public const TRACKING_MIN = -0.05;
    public const TRACKING_MAX = 0.2;

    // Shape: radii in rem.
    public const RADIUS_MIN = 0;
    public const RADIUS_MAX = 2;

    // The parent-site mark, checked from the image header before anything is decoded.
    public const MARK_MIN_HEIGHT = 96;
    public const MARK_MAX_WIDTH = 1200;
    public const MARK_MAX_HEIGHT = 400;
    public const MARK_MAX_ASPECT = 6;

    // The header's frame, in CSS pixels (whole numbers).
    public const FRAME_WIDTH_MIN = 640;
    public const FRAME_WIDTH_MAX = 2560;
    public const FRAME_PADDING_MIN = 8;
    public const FRAME_PADDING_MAX = 64;
    public const FRAME_TOP_MIN = 8;
    public const FRAME_TOP_MAX = 24;
    public const FRAME_NARROW_MIN = 320;
    public const FRAME_NARROW_MAX = 1024;
    /** The mark is 48 px tall; a narrow window may show it smaller, down to this. */
    public const FRAME_MARK_MIN = 32;
    public const FRAME_MARK_MAX = 48;

    private function __construct()
    {
    }
}
