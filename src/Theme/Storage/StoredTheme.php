<?php

declare(strict_types=1);
namespace ChitChat\Theme\Storage;

use ChitChat\Theme\Package\ThemePackageLimits;
use ChitChat\Theme\Package\ThemePackageValidator;
use ChitChat\Theme\ThemeAssets;
use ChitChat\Theme\ThemeFooter;
use ChitChat\Theme\ThemeHeader;
use ChitChat\Theme\ThemeLink;
use ChitChat\Theme\ThemePresentation;
use ChitChat\Theme\ThemeSwitches;
use UnexpectedValueException;

/**
 * The active installation theme as the pages and the generated stylesheet use it (#462 PR 4),
 * read back from the stored manifest. Every value is checked again on the way in, so a
 * hand-edited row can't put anything into a page or the stylesheet that the validator wouldn't
 * have let through: anything unexpected throws, and the caller falls back to Lantern.
 *
 * This needs no PHP extension beyond the core: pages read it on every request.
 */
final class StoredTheme
{
    private const COLOUR = '/^#[0-9a-f]{6}\z/';
    private const ROLE_KEYS = ['body', 'display', 'control', 'machine'];
    private const CASES = ['none', 'uppercase'];
    private const FALLBACKS = ['sans-serif', 'serif', 'monospace'];
    private const RADII = ['radius-1', 'radius-2', 'radius-field', 'radius-bubble', 'radius-sheet', 'radius-pill'];

    /**
     * @param non-empty-list<'light'|'dark'> $modes
     * @param array<string, array<string, string>> $colors mode => role => #rrggbb
     * @param array<string, array{font?: int, weight?: int, case?: string, tracking?: float}> $type font is the 1-based font number
     * @param list<array{family: string, fallback: string, files: list<array{ordinal: int, min: int, max: int}>}> $fonts the family is for the admin card only, never the stylesheet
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
        $fileOrdinal = 0;
        foreach (self::list($manifest['fonts'] ?? []) as $font) {
            $font = self::map($font);
            $fontIds[self::string($font['id'] ?? null)] = count($fonts) + 1;
            $fallback = $font['fallback'] ?? null;
            if (!in_array($fallback, self::FALLBACKS, true)) {
                throw new UnexpectedValueException('Invalid font fallback.');
            }
            $files = [];
            foreach (self::list($font['files'] ?? null) as $file) {
                $weight = self::map($file)['weight'] ?? null;
                [$min, $max] = is_array($weight) ? array_values($weight) + [null, null] : [$weight, $weight];
                $files[] = ['ordinal' => ++$fileOrdinal, 'min' => self::weight($min), 'max' => self::weight($max)];
            }
            if ($files === [] || $fileOrdinal > ThemePackageLimits::FONT_FILES) {
                throw new UnexpectedValueException('Invalid font files.');
            }
            $fonts[] = ['family' => self::string($font['family'] ?? null), 'fallback' => $fallback, 'files' => $files];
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
                self::string($value['alt'] ?? null),
                self::string($value['href'] ?? null),
                isset($value['link']) ? self::link($value['link']) : null,
            );
        }
        $footer = null;
        if (isset($manifest['footer'])) {
            $value = self::map($manifest['footer']);
            $footer = new ThemeFooter(
                self::string($value['lead'] ?? null),
                self::link($value['parent'] ?? null),
                isset($value['note']) ? self::string($value['note']) : null,
                array_map(self::link(...), self::list($value['links'] ?? [])),
            );
        }
        $eyebrow = isset($manifest['sign_in']) ? self::string(self::map($manifest['sign_in'])['eyebrow'] ?? null) : null;

        return new self($revision, self::string($manifest['name'] ?? null), self::string($manifest['version'] ?? null),
            isset($manifest['about']) ? self::string($manifest['about']) : null,
            $modes, $colors, $type, $fonts, $shape, $switches, $header, $footer, $eyebrow);
    }

    /** What the pages render from this theme. */
    public function presentation(): ThemePresentation
    {
        return new ThemePresentation($this->switches, $this->header, $this->footer, $this->signInEyebrow, $this->modes, $this->revision);
    }

    private static function colour(mixed $value): string
    {
        return is_string($value) && preg_match(self::COLOUR, $value) === 1 ? $value : throw new UnexpectedValueException('Invalid colour.');
    }

    private static function weight(mixed $value): int
    {
        if (!is_int($value) || $value < ThemePackageLimits::WEIGHT_MIN || $value > ThemePackageLimits::WEIGHT_MAX) {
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

    private static function bool(mixed $value): bool
    {
        return is_bool($value) ? $value : throw new UnexpectedValueException('Invalid switch.');
    }

    private static function link(mixed $value): ThemeLink
    {
        $value = self::map($value);

        return new ThemeLink(self::string($value['label'] ?? null), self::string($value['href'] ?? null),
            isset($value['lang']) ? self::string($value['lang']) : null);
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
