<?php

declare(strict_types=1);
namespace ChitChat\Theme\Storage;

use ChitChat\Theme\Package\ThemePackageLimits;
use ChitChat\Theme\Package\ThemePackageValidator;
use ChitChat\Theme\Package\ThemeText;
use ChitChat\Theme\Package\ThemeUrl;
use ChitChat\Theme\ThemeAssets;
use ChitChat\Theme\ThemeFooter;
use ChitChat\Theme\ThemeHeader;
use ChitChat\Theme\ThemeHeaderFrame;
use ChitChat\Theme\ThemeLink;
use ChitChat\Theme\ThemePresentation;
use ChitChat\Theme\ThemeSwitches;
use UnexpectedValueException;

/**
 * The active installation theme as the pages and the generated stylesheet use it (#462 PR 4),
 * read back from the stored manifest. Every value is checked again on the way in, so a
 * hand-edited row can't put anything into a page or the stylesheet that the validator wouldn't
 * have let through: typed values against their ranges, text against the package's text rules
 * and lengths (ThemeText::isClean), addresses against its address rules (ThemeUrl), file paths
 * against the archive's names. Anything unexpected throws, and the caller falls back to Lantern.
 *
 * Files are numbered as ThemeManifest stores them: each path once, by first use.
 *
 * This needs no PHP extension beyond the core and mbstring: pages read it on every request.
 */
final class StoredTheme
{
    private const COLOUR = '/^#[0-9a-f]{6}\z/';
    private const ROLE_KEYS = ['body', 'display', 'control', 'machine'];
    private const CASES = ['none', 'uppercase'];
    private const FALLBACKS = ['sans-serif', 'serif', 'monospace'];
    private const RADII = ['radius-1', 'radius-2', 'radius-field', 'radius-bubble', 'radius-sheet', 'radius-pill'];
    private const FONT_ID = '/^[a-z][a-z0-9-]{0,19}\z/';
    private const FONT_PATH = '/^fonts\/[a-z0-9][a-z0-9._-]*\.woff2\z/';
    private const LICENSE_PATH = '/^(?:fonts|licenses)\/[a-z0-9][a-z0-9._-]*\.txt\z/';

    /**
     * @param non-empty-list<'light'|'dark'> $modes
     * @param array<string, array<string, string>> $colors mode => role => #rrggbb
     * @param array<string, array{font?: int, weight?: int, case?: string, tracking?: float}> $type font is the 1-based font number
     * @param list<array{family: string, fallback: string, files: list<array{ordinal: int, min: int, max: int}>, license: int}> $fonts file ordinals and the licence number are the stored files' numbers; the family is for the admin card only, never the stylesheet
     * @param array<string, float|string> $shape
     */
    private function __construct(
        public readonly string $revision,
        public readonly string $name,
        public readonly string $version,
        public readonly ?string $about,
        public readonly array $modes,
        public readonly array $colors,
        public readonly array $type,
        public readonly array $fonts,
        public readonly array $shape,
        public readonly ThemeSwitches $switches,
        public readonly ?ThemeHeader $header,
        public readonly ?ThemeFooter $footer,
        public readonly ?string $signInEyebrow,
    ) {
    }

    /** @param array<mixed> $manifest */
    public static function read(string $revision, array $manifest, bool $hasMark): self
    {
        if (preg_match('/^[0-9a-f]{64}\z/', $revision) !== 1 || ($manifest['format'] ?? null) !== ThemePackageLimits::FORMAT) {
            throw new UnexpectedValueException('Unknown theme revision or format.');
        }
        $modes = self::list($manifest['modes'] ?? null);
        if ($modes === [] || array_diff($modes, ['light', 'dark']) !== [] || count(array_unique($modes)) !== count($modes)) {
            throw new UnexpectedValueException('Invalid theme modes.');
        }
        /** @var non-empty-list<'light'|'dark'> $modes */
        $colors = [];
        $colorSets = self::map($manifest['colors'] ?? null);
        // jsonb keeps no key order, so compare as sets.
        if (count($colorSets) !== count($modes) || array_diff(array_keys($colorSets), $modes) !== []) {
            throw new UnexpectedValueException('Invalid theme colours.');
        }
        foreach ($modes as $mode) {
            $set = self::map($colorSets[$mode] ?? null);
            foreach (ThemePackageValidator::ROLES as $role) {
                if (!isset($set[$role]) && in_array($role, ThemePackageValidator::OPTIONAL_ROLES, true)) {
                    continue;
                }
                $colors[$mode][$role] = self::colour($set[$role] ?? null);
            }
            if (array_diff(array_keys($set), ThemePackageValidator::ROLES) !== []) {
                throw new UnexpectedValueException('Unknown theme colour role.');
            }
        }

        $fonts = [];
        $fontIds = [];
        $fontFiles = [];
        $licences = [];
        $uses = 0;
        foreach (self::list($manifest['fonts'] ?? []) as $font) {
            $font = self::map($font);
            $id = $font['id'] ?? null;
            if (!is_string($id) || preg_match(self::FONT_ID, $id) !== 1 || isset($fontIds[$id])) {
                throw new UnexpectedValueException('Invalid font id.');
            }
            $fontIds[$id] = count($fonts) + 1;
            $fallback = $font['fallback'] ?? null;
            if (!in_array($fallback, self::FALLBACKS, true)) {
                throw new UnexpectedValueException('Invalid font fallback.');
            }
            $files = [];
            foreach (self::list($font['files'] ?? null) as $file) {
                $file = self::map($file);
                $path = self::path($file['file'] ?? null, self::FONT_PATH);
                $weight = $file['weight'] ?? null;
                if (is_array($weight) && (!array_is_list($weight) || count($weight) !== 2)) {
                    throw new UnexpectedValueException('Invalid weight range.');
                }
                [$min, $max] = is_array($weight) ? [self::weight($weight[0]), self::weight($weight[1])] : [self::weight($weight), self::weight($weight)];
                if ($min > $max) {
                    throw new UnexpectedValueException('Reversed weight range.');
                }
                if (!isset($fontFiles[$path])) {
                    $fontFiles[$path] = count($fontFiles) + 1;
                }
                $files[] = ['ordinal' => $fontFiles[$path], 'min' => $min, 'max' => $max];
                ++$uses;
            }
            if ($files === [] || $uses > ThemePackageLimits::FONT_FILES) {
                throw new UnexpectedValueException('Invalid font files.');
            }
            $licence = self::path($font['license'] ?? null, self::LICENSE_PATH);
            if (!isset($licences[$licence])) {
                $licences[$licence] = count($licences) + 1;
            }
            $fonts[] = ['family' => self::text($font['family'] ?? null, ThemePackageLimits::FAMILY_LENGTH), 'fallback' => $fallback,
                'files' => $files, 'license' => $licences[$licence]];
        }
        if (count($fonts) > ThemePackageLimits::FONTS) {
            throw new UnexpectedValueException('Too many fonts.');
        }

        $type = [];
        foreach (self::map($manifest['type'] ?? []) as $role => $value) {
            if (!in_array($role, self::ROLE_KEYS, true)) {
                throw new UnexpectedValueException('Unknown type role.');
            }
            $value = self::map($value);
            $entry = [];
            if (array_key_exists('font', $value)) {
                $entry['font'] = $fontIds[self::string($value['font'])] ?? throw new UnexpectedValueException('Unknown font.');
            }
            if (array_key_exists('weight', $value)) {
                $entry['weight'] = self::weight($value['weight']);
            }
            if (array_key_exists('case', $value)) {
                $entry['case'] = in_array($value['case'], self::CASES, true) ? $value['case'] : throw new UnexpectedValueException('Invalid case.');
            }
            if (array_key_exists('tracking', $value)) {
                $entry['tracking'] = self::number($value['tracking'], ThemePackageLimits::TRACKING_MIN, ThemePackageLimits::TRACKING_MAX);
            }
            $type[$role] = $entry;
        }

        $shape = [];
        foreach (self::map($manifest['shape'] ?? []) as $radius => $value) {
            if (!in_array($radius, self::RADII, true)) {
                throw new UnexpectedValueException('Unknown radius.');
            }
            $shape[$radius] = $radius === 'radius-pill' && $value === 'pill'
                ? 'pill'
                : self::number($value, ThemePackageLimits::RADIUS_MIN, ThemePackageLimits::RADIUS_MAX);
        }

        $switchValues = self::map($manifest['switches'] ?? []);
        $presenceStyle = $switchValues['presence_style'] ?? 'ring';
        if (!in_array($presenceStyle, ThemeSwitches::PRESENCE_STYLES, true)) {
            throw new UnexpectedValueException('Unknown presence style.');
        }
        $switches = new ThemeSwitches(
            presenceStyle: $presenceStyle,
            warmGlow: self::bool($switchValues['warm_glow'] ?? true),
            signInIllustration: self::bool($switchValues['sign_in_illustration'] ?? true),
            panelShadows: self::bool($switchValues['panel_shadows'] ?? true),
        );

        $header = null;
        if (isset($manifest['header'])) {
            if (!$hasMark) {
                throw new UnexpectedValueException('The theme header has no mark.');
            }
            $value = self::map($manifest['header']);
            $header = new ThemeHeader(
                ThemeAssets::markUrl($revision),
                self::text($value['alt'] ?? null, ThemePackageLimits::LABEL_LENGTH),
                self::url($value['href'] ?? null),
                isset($value['link']) ? self::link($value['link'], ThemePackageLimits::HEADER_LINK_LABEL_LENGTH, false) : null,
                isset($value['frame']) ? self::frame($value['frame']) : null,
            );
        }
        $footer = null;
        if (isset($manifest['footer'])) {
            $value = self::map($manifest['footer']);
            $links = self::list($value['links'] ?? []);
            if (count($links) > ThemePackageLimits::FOOTER_LINKS) {
                throw new UnexpectedValueException('Too many footer links.');
            }
            $footer = new ThemeFooter(
                self::text($value['lead'] ?? null, ThemePackageLimits::LABEL_LENGTH),
                self::link($value['parent'] ?? null, ThemePackageLimits::LABEL_LENGTH, false),
                isset($value['note']) ? self::text($value['note'], ThemePackageLimits::NOTE_LENGTH) : null,
                array_map(static fn (mixed $link): ThemeLink => self::link($link, ThemePackageLimits::LABEL_LENGTH, true), $links),
            );
        }
        $eyebrow = isset($manifest['sign_in'])
            ? self::text(self::map($manifest['sign_in'])['eyebrow'] ?? null, ThemePackageLimits::EYEBROW_LENGTH)
            : null;

        return new self($revision, self::text($manifest['name'] ?? null, ThemePackageLimits::NAME_LENGTH),
            self::text($manifest['version'] ?? null, ThemePackageLimits::VERSION_LENGTH),
            isset($manifest['about']) ? self::text($manifest['about'], ThemePackageLimits::ABOUT_LENGTH) : null,
            $modes, $colors, $type, $fonts, $shape, $switches, $header, $footer, $eyebrow);
    }

    /** What the pages render from this theme. */
    public function presentation(): ThemePresentation
    {
        return new ThemePresentation($this->switches, $this->header, $this->footer, $this->signInEyebrow, $this->modes, $this->revision, $this->name);
    }

    /** The header's frame as the validator accepted it: known keys, whole pixels, each in its range. */
    private static function frame(mixed $value): ThemeHeaderFrame
    {
        $value = self::map($value);
        if (array_diff(array_keys($value), ['width', 'padding', 'top', 'narrow']) !== []) {
            throw new UnexpectedValueException('Unknown frame value.');
        }
        $narrow = null;
        if (isset($value['narrow'])) {
            $narrow = self::map($value['narrow']);
            if (array_diff(array_keys($narrow), ['max_width', 'mark_height']) !== []) {
                throw new UnexpectedValueException('Unknown frame value.');
            }
        }

        return new ThemeHeaderFrame(
            self::pixels($value['width'] ?? null, ThemePackageLimits::FRAME_WIDTH_MIN, ThemePackageLimits::FRAME_WIDTH_MAX),
            self::pixels($value['padding'] ?? null, ThemePackageLimits::FRAME_PADDING_MIN, ThemePackageLimits::FRAME_PADDING_MAX),
            self::pixels($value['top'] ?? null, ThemePackageLimits::FRAME_TOP_MIN, ThemePackageLimits::FRAME_TOP_MAX),
            $narrow === null ? null : self::pixels($narrow['max_width'] ?? null, ThemePackageLimits::FRAME_NARROW_MIN, ThemePackageLimits::FRAME_NARROW_MAX),
            $narrow === null ? null : self::pixels($narrow['mark_height'] ?? null, ThemePackageLimits::FRAME_MARK_MIN, ThemePackageLimits::FRAME_MARK_MAX),
        );
    }

    private static function pixels(mixed $value, int $min, int $max): int
    {
        return is_int($value) && $value >= $min && $value <= $max ? $value : throw new UnexpectedValueException('Invalid pixel value.');
    }

    private static function colour(mixed $value): string
    {
        return is_string($value) && preg_match(self::COLOUR, $value) === 1 ? $value : throw new UnexpectedValueException('Invalid colour.');
    }

    private static function weight(mixed $value): int
    {
        if (!is_int($value) || $value < ThemePackageLimits::WEIGHT_MIN || $value > ThemePackageLimits::WEIGHT_MAX
            || $value % ThemePackageLimits::WEIGHT_STEP !== 0) {
            throw new UnexpectedValueException('Invalid weight.');
        }

        return $value;
    }

    private static function number(mixed $value, float $min, float $max): float
    {
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || $value < $min || $value > $max) {
            throw new UnexpectedValueException('Invalid number.');
        }

        return (float) $value;
    }

    private static function string(mixed $value): string
    {
        return is_string($value) && $value !== '' ? $value : throw new UnexpectedValueException('Invalid text.');
    }

    /** Text as the validator accepted it: its text rules and length. */
    private static function text(mixed $value, int $maxLength): string
    {
        return ThemeText::isClean($value, $maxLength) && is_string($value) ? $value : throw new UnexpectedValueException('Invalid text.');
    }

    private static function url(mixed $value): string
    {
        return ThemeUrl::problem($value) === null && is_string($value) ? $value : throw new UnexpectedValueException('Invalid address.');
    }

    /** A file path as the archive accepts it, and as stored. */
    private static function path(mixed $value, string $pattern): string
    {
        return is_string($value) && strlen($value) <= ThemePackageLimits::ENTRY_NAME_LENGTH && preg_match($pattern, $value) === 1
            && !str_contains($value, '..')
            ? $value
            : throw new UnexpectedValueException('Invalid file path.');
    }

    private static function bool(mixed $value): bool
    {
        return is_bool($value) ? $value : throw new UnexpectedValueException('Invalid switch.');
    }

    private static function link(mixed $value, int $labelLength, bool $withLang): ThemeLink
    {
        $value = self::map($value);
        $lang = $value['lang'] ?? null;
        if ($lang !== null && (!$withLang || ThemeUrl::langProblem($lang) !== null || !is_string($lang))) {
            throw new UnexpectedValueException('Invalid link language.');
        }

        return new ThemeLink(self::text($value['label'] ?? null, $labelLength), self::url($value['href'] ?? null), $lang);
    }

    /** @return array<string, mixed> */
    private static function map(mixed $value): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new UnexpectedValueException('Expected an object.');
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /** @return list<mixed> */
    private static function list(mixed $value): array
    {
        return is_array($value) && array_is_list($value) ? $value : throw new UnexpectedValueException('Expected a list.');
    }
}
