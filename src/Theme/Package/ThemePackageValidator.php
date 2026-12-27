<?php

declare(strict_types=1);
namespace ChitChat\Theme\Package;

use ChitChat\Theme\ThemeFooter;
use ChitChat\Theme\ThemeHeader;
use ChitChat\Theme\ThemeHeaderFrame;
use ChitChat\Theme\ThemeLink;
use ChitChat\Theme\ThemeSwitches;
use JsonException;
use stdClass;

/**
 * Validates an installation theme package (#462, spec sections 2 and 3) before anything is
 * stored: the archive, then theme.json section by section, then the files it names and the
 * contrast pairs. A refusal lists every problem at once, each with its manifest key.
 *
 * The package comes from an operator, but it is treated as untrusted input throughout: limits
 * are in ThemePackageLimits, unknown keys are refused at every level, every value is parsed
 * into its type, and only those parsed values leave this class.
 */
final class ThemePackageValidator
{
    public const MODES = ['light', 'dark'];
    /** The colour roles of spec 1a and 1b. Each is required per declared mode, except the stripe. */
    public const ROLES = [
        'ground', 'surface', 'raised', 'line', 'field-line', 'text', 'text-muted',
        'signature', 'on-signature', 'signature-text', 'signature-hover', 'outgoing', 'on-outgoing',
        'presence', 'presence-text', 'presence-wash', 'unsure-line', 'warning', 'steward', 'error',
        'live', 'mention', 'mention-text', 'mention-wash', 'accent-stripe',
    ];
    /** Leaving the stripe out means no stripe, as in Lantern. */
    public const OPTIONAL_ROLES = ['accent-stripe'];
    /** Each type role's keys, and the weight Lantern uses for it when the theme gives none. */
    private const TYPE_KEYS = [
        'body' => ['font', 'weight'],
        'display' => ['font', 'weight', 'case', 'tracking'],
        'control' => ['font', 'weight', 'case', 'tracking'],
        'machine' => ['font', 'tracking'],
    ];
    private const LANTERN_WEIGHTS = ['body' => 400, 'display' => 700, 'control' => 600, 'machine' => 400];
    private const CASES = ['none', 'uppercase'];
    private const FALLBACKS = ['sans-serif', 'serif', 'monospace'];
    private const RADII = ['radius-1', 'radius-2', 'radius-field', 'radius-bubble', 'radius-sheet', 'radius-pill'];
    private const SWITCHES = ['presence_style', 'warm_glow', 'sign_in_illustration', 'panel_shadows'];
    // \z, not $: $ also matches before a trailing newline.
    private const FONT_ID = '/^[a-z][a-z0-9-]{0,19}\z/';
    private const COLOUR = '/^#[0-9a-fA-F]{6}\z/';

    /** @var list<ThemeProblem> */
    private array $problems = [];
    /** @var array<string, string> file name => bytes */
    private array $files = [];
    /** @var array<string, true> files the manifest names */
    private array $referenced = [];
    /** @var list<string> every well-formed font id, even of a font refused for another reason */
    private array $fontIds = [];

    /**
     * Whether this PHP can validate packages: ZIP, intl (NFC) and GD with PNG and WebP. Without
     * them theme upload is unavailable and the admin card says why, as with the icon.
     *
     * The intl extension itself, not a Normalizer class: a library brings a polyfill of that
     * class, whose NFC is not ICU's for some newer combining marks.
     */
    public static function available(): bool
    {
        return class_exists(\ZipArchive::class) && extension_loaded('intl') && class_exists(\Normalizer::class)
            && function_exists('imagecreatefromstring') && function_exists('imagepng') && function_exists('imagecreatefromwebp');
    }

    /** @throws ThemePackageRefused with every problem found */
    public static function validate(string $zipBytes): ThemePackage
    {
        return (new self())->run($zipBytes);
    }

    private function run(string $zipBytes): ThemePackage
    {
        $this->files = ThemeArchive::read($zipBytes, $this->problems);
        if (!isset($this->files['theme.json'])) {
            if ($this->problems === []) {
                $this->problem('archive: theme.json', 'is missing; it must be at the top of the ZIP');
            }
            $this->refuse();
        }
        $manifest = $this->decode($this->files['theme.json']);
        $this->referenced['theme.json'] = true;
        if ($manifest === null) {
            $this->refuse();
        }

        $top = $this->object($manifest, '', ['format', 'name', 'version', 'about', 'modes', 'colors', 'type', 'fonts', 'shape', 'switches', 'header', 'footer', 'sign_in'], ['format', 'name', 'version', 'modes', 'colors']);
        if ($top === null) {
            $this->refuse();
        }
        if (array_key_exists('format', $top) && $top['format'] !== ThemePackageLimits::FORMAT) {
            $this->problem('format', 'must be ' . ThemePackageLimits::FORMAT . '; this version of ChitChat reads no other');
        }
        $name = $this->text($top, 'name', 'name', ThemePackageLimits::NAME_LENGTH);
        $version = $this->text($top, 'version', 'version', ThemePackageLimits::VERSION_LENGTH);
        $about = array_key_exists('about', $top) ? $this->text($top, 'about', 'about', ThemePackageLimits::ABOUT_LENGTH) : null;
        // A missing key is already reported as required; these parse only what is there.
        $modes = array_key_exists('modes', $top) ? $this->modes($top['modes']) : null;
        $colors = array_key_exists('colors', $top) ? $this->colors($top['colors'], $modes) : null;
        $fonts = array_key_exists('fonts', $top) ? $this->fonts($top['fonts']) : [];
        $type = array_key_exists('type', $top) ? $this->type($top['type'], $fonts) : [];
        $shape = array_key_exists('shape', $top) ? $this->shape($top['shape']) : [];
        $switches = array_key_exists('switches', $top) ? $this->switches($top['switches']) : new ThemeSwitches();
        [$header, $markPng] = array_key_exists('header', $top) ? $this->header($top['header']) : [null, null];
        $footer = array_key_exists('footer', $top) ? $this->footer($top['footer']) : null;
        $eyebrow = array_key_exists('sign_in', $top) ? $this->signIn($top['sign_in']) : null;

        foreach (array_keys($this->files) as $file) {
            if (!isset($this->referenced[$file])) {
                $this->problem('archive: ' . $file, 'is not named in theme.json; remove it from the ZIP');
            }
        }
        if ($this->problems !== [] || $name === null || $version === null || $modes === null || $colors === null) {
            $this->refuse();
        }

        return new ThemePackage($name, $version, $about, $modes, $colors, $type, $fonts, $shape, $switches, $header, $markPng, $footer, $eyebrow);
    }

    // ---- theme.json -------------------------------------------------------------------------

    private function decode(string $json): mixed
    {
        if (str_starts_with($json, "\u{FEFF}")) {
            $json = substr($json, 3);
        }
        if (!mb_check_encoding($json, 'UTF-8')) {
            $this->problem('theme.json', 'must be UTF-8');

            return null;
        }
        try {
            // Objects stay objects, so {} and [] can't be confused.
            return json_decode($json, false, ThemePackageLimits::MANIFEST_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $this->problem('theme.json', 'is not valid JSON (' . $exception->getMessage() . ')');

            return null;
        }
    }

    /** @return non-empty-list<string>|null */
    private function modes(mixed $value): ?array
    {
        if (!is_array($value) || $value === [] || !array_is_list($value)) {
            $this->problem('modes', 'must be ["dark"], ["light"] or ["light", "dark"]');

            return null;
        }
        $modes = [];
        foreach ($value as $mode) {
            if (!in_array($mode, self::MODES, true) || in_array($mode, $modes, true)) {
                $this->problem('modes', 'must be ["dark"], ["light"] or ["light", "dark"]');

                return null;
            }
            $modes[] = $mode;
        }

        return $modes;
    }

    /**
     * @param list<string>|null $modes
     * @return array<string, array<string, string>>|null
     */
    private function colors(mixed $value, ?array $modes): ?array
    {
        if ($modes === null) {
            return null;
        }
        $sets = $this->object($value, 'colors', self::MODES, $modes);
        if ($sets === null) {
            return null;
        }
        $result = [];
        foreach ($modes as $mode) {
            if (!array_key_exists($mode, $sets)) {
                continue;
            }
            $key = "colors.{$mode}";
            $roles = $this->object($sets[$mode], $key, self::ROLES, array_values(array_diff(self::ROLES, self::OPTIONAL_ROLES)));
            if ($roles === null) {
                continue;
            }
            $colours = [];
            foreach ($roles as $role => $hex) {
                if (!is_string($hex) || preg_match(self::COLOUR, $hex) !== 1) {
                    $this->problem("{$key}.{$role}", 'must be a colour written #rrggbb');
                    continue;
                }
                $colours[$role] = strtolower($hex);
            }
            // Contrast only once the set is complete and well-formed, so a missing or malformed role
            // is reported once, as itself.
            $required = array_diff(self::ROLES, self::OPTIONAL_ROLES);
            if (count($colours) === count($roles) && array_diff($required, array_keys($colours)) === []) {
                foreach (ThemeContrast::problems($mode, $colours) as $problem) {
                    $this->problems[] = $problem;
                }
                $result[$mode] = $colours;
            }
        }
        foreach (array_diff(array_keys($sets), $modes) as $extra) {
            $this->problem("colors.{$extra}", 'is a mode the theme doesn\'t declare in modes');
        }

        return count($result) === count($modes) ? $result : null;
    }

    /** @return list<ThemeFont> */
    private function fonts(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            $this->problem('fonts', 'must be a list');

            return [];
        }
        if (count($value) > ThemePackageLimits::FONTS) {
            $this->problem('fonts', 'must have at most ' . ThemePackageLimits::FONTS . ' entries');

            return [];
        }
        $fonts = [];
        $ids = [];
        $fileCount = 0;
        foreach ($value as $index => $entry) {
            $key = "fonts[{$index}]";
            $font = $this->object($entry, $key, ['id', 'family', 'fallback', 'files', 'license'], ['id', 'family', 'fallback', 'files', 'license']);
            if ($font === null) {
                continue;
            }
            $id = $font['id'];
            if (!is_string($id) || preg_match(self::FONT_ID, $id) !== 1) {
                $this->problem("{$key}.id", 'must be a short lower-case name such as "display"');
                $id = null;
            } elseif (in_array($id, $ids, true)) {
                $this->problem("{$key}.id", 'is used by another font');
                $id = null;
            } else {
                $ids[] = $id;
                $this->fontIds[] = $id;
            }
            $family = $this->text($font, 'family', "{$key}.family", ThemePackageLimits::FAMILY_LENGTH);
            $fallback = $font['fallback'];
            if (!in_array($fallback, self::FALLBACKS, true)) {
                $this->problem("{$key}.fallback", 'must be sans-serif, serif or monospace');
                $fallback = null;
            }
            $files = [];
            if (!is_array($font['files']) || $font['files'] === [] || !array_is_list($font['files'])) {
                $this->problem("{$key}.files", 'must be a list of at least one file');
            } else {
                foreach ($font['files'] as $fileIndex => $fileEntry) {
                    ++$fileCount;
                    $file = $this->fontFile($fileEntry, "{$key}.files[{$fileIndex}]");
                    if ($file !== null) {
                        $files[] = $file;
                    }
                }
            }
            $licensePath = $this->reference($font['license'], "{$key}.license", ['txt']);
            $license = null;
            if ($licensePath !== null) {
                $license = $this->files[$licensePath];
                if (!mb_check_encoding($license, 'UTF-8')) {
                    $this->problem("{$key}.license", 'must be a UTF-8 text file');
                    $license = null;
                }
            }
            if ($id !== null && $family !== null && is_string($fallback) && $files !== [] && count($files) === count((array) $font['files']) && $licensePath !== null && $license !== null) {
                $fonts[] = new ThemeFont($id, $family, $fallback, $files, $licensePath, $license);
            }
        }
        if ($fileCount > ThemePackageLimits::FONT_FILES) {
            $this->problem('fonts', 'may name at most ' . ThemePackageLimits::FONT_FILES . ' font files in all');
        }

        return $fonts;
    }

    private function fontFile(mixed $value, string $key): ?ThemeFontFile
    {
        $entry = $this->object($value, $key, ['file', 'weight'], ['file', 'weight']);
        if ($entry === null) {
            return null;
        }
        $path = $this->reference($entry['file'], "{$key}.file", ['woff2']);
        if ($path !== null && ($problem = Woff2Check::problem($this->files[$path])) !== null) {
            $this->problem("{$key}.file", $problem);
            $path = null;
        }
        $weight = $entry['weight'];
        if (is_array($weight) && array_is_list($weight) && count($weight) === 2 && $this->isWeight($weight[0]) && $this->isWeight($weight[1]) && $weight[0] < $weight[1]) {
            [$min, $max] = [(int) $weight[0], (int) $weight[1]];
        } elseif ($this->isWeight($weight)) {
            $min = $max = (int) $weight;
        } else {
            $this->problem("{$key}.weight", 'must be a weight from 100 to 900 in steps of 100, or a [min, max] range of them');

            return null;
        }

        return $path === null ? null : new ThemeFontFile($path, $min, $max, $this->files[$path]);
    }

    /**
     * @param list<ThemeFont> $fonts
     * @return array<string, ThemeTypeRole>
     */
    private function type(mixed $value, array $fonts): array
    {
        $roles = $this->object($value, 'type', array_keys(self::TYPE_KEYS), []);
        if ($roles === null) {
            return [];
        }
        $byId = [];
        foreach ($fonts as $font) {
            $byId[$font->id] = $font;
        }
        $result = [];
        foreach ($roles as $role => $entry) {
            $key = "type.{$role}";
            $fields = $this->object($entry, $key, self::TYPE_KEYS[$role], []);
            if ($fields === null) {
                continue;
            }
            $ok = true;
            $font = $fields['font'] ?? null;
            if ($font !== null && (!is_string($font) || !in_array($font, $this->fontIds, true))) {
                $this->problem("{$key}.font", 'must be the id of a font in fonts');
                $ok = false;
            } elseif (is_string($font) && !isset($byId[$font])) {
                // The font itself was refused, and says why; no second problem here.
                $ok = false;
            }
            $weight = $fields['weight'] ?? null;
            if ($weight !== null && !$this->isWeight($weight)) {
                $this->problem("{$key}.weight", 'must be a weight from 100 to 900 in steps of 100');
                $ok = false;
            }
            $case = $fields['case'] ?? null;
            if ($case !== null && !in_array($case, self::CASES, true)) {
                $this->problem("{$key}.case", 'must be none or uppercase');
                $ok = false;
            }
            $tracking = $fields['tracking'] ?? null;
            if ($tracking !== null && (!(is_int($tracking) || is_float($tracking)) || $tracking < ThemePackageLimits::TRACKING_MIN || $tracking > ThemePackageLimits::TRACKING_MAX)) {
                $this->problem("{$key}.tracking", 'must be a number from -0.05 to 0.2 (em)');
                $ok = false;
            }
            // The weight the role will use must be one the font ships.
            $used = is_int($weight) ? $weight : self::LANTERN_WEIGHTS[$role];
            if ($ok && is_string($font) && !$byId[$font]->covers($used)) {
                $this->problem("{$key}.font", "has no file for weight {$used}");
                $ok = false;
            }
            if ($ok) {
                $result[$role] = new ThemeTypeRole(
                    is_string($font) ? $font : null,
                    is_int($weight) ? $weight : null,
                    is_string($case) ? $case : null,
                    $tracking === null ? null : (float) $tracking,
                );
            }
        }

        return $result;
    }

    /** @return array<string, float|string> */
    private function shape(mixed $value): array
    {
        $radii = $this->object($value, 'shape', self::RADII, []);
        if ($radii === null) {
            return [];
        }
        $result = [];
        foreach ($radii as $radius => $rem) {
            if ($radius === 'radius-pill' && $rem === 'pill') {
                $result[$radius] = 'pill';
            } elseif ((is_int($rem) || is_float($rem)) && $rem >= ThemePackageLimits::RADIUS_MIN && $rem <= ThemePackageLimits::RADIUS_MAX) {
                $result[$radius] = (float) $rem;
            } else {
                $this->problem("shape.{$radius}", 'must be a number of rem from 0 to 2' . ($radius === 'radius-pill' ? ', or "pill"' : ''));
            }
        }

        return $result;
    }

    private function switches(mixed $value): ThemeSwitches
    {
        $switches = $this->object($value, 'switches', self::SWITCHES, []);
        if ($switches === null) {
            return new ThemeSwitches();
        }
        $style = $switches['presence_style'] ?? 'ring';
        if (!in_array($style, ThemeSwitches::PRESENCE_STYLES, true)) {
            $this->problem('switches.presence_style', 'must be ring or lamp');
            $style = 'ring';
        }
        $flags = [];
        foreach (['warm_glow', 'sign_in_illustration', 'panel_shadows'] as $flag) {
            $flags[$flag] = $switches[$flag] ?? true;
            if (!is_bool($flags[$flag])) {
                $this->problem("switches.{$flag}", 'must be true or false');
                $flags[$flag] = true;
            }
        }

        return new ThemeSwitches((string) $style, (bool) $flags['warm_glow'], (bool) $flags['sign_in_illustration'], (bool) $flags['panel_shadows']);
    }

    /** @return array{0: ?ThemeHeader, 1: ?string} [header, re-encoded mark] */
    private function header(mixed $value): array
    {
        $header = $this->object($value, 'header', ['mark', 'alt', 'href', 'link', 'frame'], ['mark', 'alt', 'href']);
        if ($header === null) {
            return [null, null];
        }
        $png = null;
        $mark = $this->reference($header['mark'] ?? null, 'header.mark', ['png', 'webp']);
        if ($mark !== null) {
            [$png, $problem] = ThemeMark::reencode($this->files[$mark]);
            if ($problem !== null) {
                $this->problem('header.mark', $problem);
            }
        }
        $alt = $this->text($header, 'alt', 'header.alt', ThemePackageLimits::LABEL_LENGTH);
        $href = $this->url($header['href'] ?? null, 'header.href');
        $link = null;
        $linkOk = true;
        if (array_key_exists('link', $header)) {
            $link = $this->link($header['link'], 'header.link', ThemePackageLimits::HEADER_LINK_LABEL_LENGTH, false);
            $linkOk = $link !== null;
        }
        $frame = null;
        $frameOk = true;
        if (array_key_exists('frame', $header)) {
            $frame = $this->frame($header['frame']);
            $frameOk = $frame !== null;
        }
        if ($mark === null || $png === null || $alt === null || $href === null || !$linkOk || !$frameOk) {
            return [null, null];
        }

        return [new ThemeHeader($mark, $alt, $href, $link, $frame), $png];
    }

    /** Where the bar puts its mark and link: whole pixels, each within its range. */
    private function frame(mixed $value): ?ThemeHeaderFrame
    {
        $frame = $this->object($value, 'header.frame', ['width', 'padding', 'top', 'narrow'], ['width', 'padding', 'top']);
        if ($frame === null) {
            return null;
        }
        $width = $this->pixels($frame, 'width', 'header.frame.width', ThemePackageLimits::FRAME_WIDTH_MIN, ThemePackageLimits::FRAME_WIDTH_MAX);
        $padding = $this->pixels($frame, 'padding', 'header.frame.padding', ThemePackageLimits::FRAME_PADDING_MIN, ThemePackageLimits::FRAME_PADDING_MAX);
        $top = $this->pixels($frame, 'top', 'header.frame.top', ThemePackageLimits::FRAME_TOP_MIN, ThemePackageLimits::FRAME_TOP_MAX);
        $narrowWidth = null;
        $narrowMark = null;
        $narrowOk = true;
        if (array_key_exists('narrow', $frame)) {
            $narrow = $this->object($frame['narrow'], 'header.frame.narrow', ['max_width', 'mark_height'], ['max_width', 'mark_height']);
            if ($narrow !== null) {
                $narrowWidth = $this->pixels($narrow, 'max_width', 'header.frame.narrow.max_width', ThemePackageLimits::FRAME_NARROW_MIN, ThemePackageLimits::FRAME_NARROW_MAX);
                $narrowMark = $this->pixels($narrow, 'mark_height', 'header.frame.narrow.mark_height', ThemePackageLimits::FRAME_MARK_MIN, ThemePackageLimits::FRAME_MARK_MAX);
            }
            $narrowOk = $narrowWidth !== null && $narrowMark !== null;
        }
        if ($width === null || $padding === null || $top === null || !$narrowOk) {
            return null;
        }

        return new ThemeHeaderFrame($width, $padding, $top, $narrowWidth, $narrowMark);
    }

    private function footer(mixed $value): ?ThemeFooter
    {
        $footer = $this->object($value, 'footer', ['lead', 'parent', 'note', 'links'], ['lead', 'parent']);
        if ($footer === null) {
            return null;
        }
        $lead = $this->text($footer, 'lead', 'footer.lead', ThemePackageLimits::LABEL_LENGTH);
        $parent = array_key_exists('parent', $footer) ? $this->link($footer['parent'], 'footer.parent', ThemePackageLimits::LABEL_LENGTH, false) : null;
        $note = array_key_exists('note', $footer) ? $this->text($footer, 'note', 'footer.note', ThemePackageLimits::NOTE_LENGTH) : null;
        $links = [];
        $linksOk = true;
        if (array_key_exists('links', $footer)) {
            $list = $footer['links'];
            if (!is_array($list) || !array_is_list($list) || count($list) > ThemePackageLimits::FOOTER_LINKS) {
                $this->problem('footer.links', 'must be a list of at most ' . ThemePackageLimits::FOOTER_LINKS . ' links');
                $linksOk = false;
            } else {
                foreach ($list as $index => $entry) {
                    $link = $this->link($entry, "footer.links[{$index}]", ThemePackageLimits::LABEL_LENGTH, true);
                    if ($link === null) {
                        $linksOk = false;
                    } else {
                        $links[] = $link;
                    }
                }
            }
        }
        $noteOk = !array_key_exists('note', $footer) || $note !== null;
        if ($lead === null || $parent === null || !$noteOk || !$linksOk) {
            return null;
        }

        return new ThemeFooter($lead, $parent, $note, $links);
    }

    private function signIn(mixed $value): ?string
    {
        $signIn = $this->object($value, 'sign_in', ['eyebrow'], ['eyebrow']);

        return $signIn === null ? null : $this->text($signIn, 'eyebrow', 'sign_in.eyebrow', ThemePackageLimits::EYEBROW_LENGTH);
    }

    // ---- shared pieces ----------------------------------------------------------------------

    /**
     * A JSON object as an array, after refusing unknown keys and reporting missing ones. Null
     * when the value isn't an object at all.
     *
     * @param list<string> $allowed
     * @param list<string> $required
     * @return array<string, mixed>|null
     */
    private function object(mixed $value, string $key, array $allowed, array $required): ?array
    {
        if (!$value instanceof stdClass) {
            $this->problem($key === '' ? 'theme.json' : $key, 'must be an object');

            return null;
        }
        $fields = get_object_vars($value);
        $prefix = $key === '' ? '' : $key . '.';
        foreach ($fields as $field => $fieldValue) {
            if (!in_array($field, $allowed, true)) {
                $this->problem($prefix . self::printableKey((string) $field), 'is not a known key');
                unset($fields[$field]);
            } elseif ($fieldValue === null) {
                // null never means "unset": an optional key is left out instead.
                $this->problem($prefix . $field, 'must not be null; leave the key out instead');
                unset($fields[$field]);
            }
        }
        foreach ($required as $field) {
            if (!array_key_exists($field, $fields)) {
                $this->problem($prefix . $field, 'is required');
            }
        }

        return $fields;
    }

    /** @param array<string, mixed> $fields */
    private function text(array $fields, string $field, string $key, int $maxLength): ?string
    {
        if (!array_key_exists($field, $fields)) {
            return null;
        }
        [$text, $problem] = ThemeText::clean($fields[$field], $maxLength);
        if ($problem !== null) {
            $this->problem($key, $problem);
        }

        return $text;
    }

    /**
     * A whole number of pixels within a range. A missing key is already reported as required.
     *
     * @param array<string, mixed> $fields
     */
    private function pixels(array $fields, string $field, string $key, int $min, int $max): ?int
    {
        if (!array_key_exists($field, $fields)) {
            return null;
        }
        $value = $fields[$field];
        if (!is_int($value) || $value < $min || $value > $max) {
            $this->problem($key, "must be a whole number of pixels from {$min} to {$max}");

            return null;
        }

        return $value;
    }

    private function url(mixed $value, string $key): ?string
    {
        $problem = ThemeUrl::problem($value);
        if ($problem !== null) {
            $this->problem($key, $problem);

            return null;
        }

        return (string) $value;
    }

    private function link(mixed $value, string $key, int $labelLength, bool $withLang): ?ThemeLink
    {
        $allowed = $withLang ? ['label', 'href', 'lang'] : ['label', 'href'];
        $fields = $this->object($value, $key, $allowed, ['label', 'href']);
        if ($fields === null) {
            return null;
        }
        $label = $this->text($fields, 'label', "{$key}.label", $labelLength);
        $href = array_key_exists('href', $fields) ? $this->url($fields['href'], "{$key}.href") : null;
        $lang = null;
        $langOk = true;
        if (array_key_exists('lang', $fields)) {
            $problem = ThemeUrl::langProblem($fields['lang']);
            if ($problem !== null) {
                $this->problem("{$key}.lang", $problem);
                $langOk = false;
            } else {
                $lang = (string) $fields['lang'];
            }
        }

        return $label === null || $href === null || !$langOk ? null : new ThemeLink($label, $href, $lang);
    }

    /**
     * A file the manifest names: it must be in the package with one of the given extensions.
     * Marks it as referenced; null (with a problem) otherwise.
     *
     * @param list<string> $extensions
     */
    private function reference(mixed $value, string $key, array $extensions): ?string
    {
        if (!is_string($value) || $value === '') {
            $this->problem($key, 'must name a file in the package');

            return null;
        }
        if (!isset($this->files[$value])) {
            $this->problem($key, 'names a file that isn\'t in the package');

            return null;
        }
        $this->referenced[$value] = true;
        if (!in_array(pathinfo($value, PATHINFO_EXTENSION), $extensions, true)) {
            $this->problem($key, 'must name a .' . implode(' or .', $extensions) . ' file');

            return null;
        }

        return $value;
    }

    private function isWeight(mixed $value): bool
    {
        return is_int($value) && $value >= ThemePackageLimits::WEIGHT_MIN && $value <= ThemePackageLimits::WEIGHT_MAX
            && $value % ThemePackageLimits::WEIGHT_STEP === 0;
    }

    private function problem(string $key, string $message): void
    {
        $this->problems[] = new ThemeProblem($key, $message);
    }

    private function refuse(): never
    {
        if ($this->problems === []) {
            throw new ThemePackageRefused([new ThemeProblem('theme.json', 'could not be read')]);
        }
        $shown = array_slice($this->problems, 0, ThemePackageLimits::PROBLEMS);
        $more = count($this->problems) - count($shown);
        if ($more > 0) {
            $shown[] = new ThemeProblem('theme package', "and {$more} more " . ($more === 1 ? 'problem' : 'problems'));
        }
        throw new ThemePackageRefused($shown);
    }

    /** A key from the package as it can be shown in a message. */
    private static function printableKey(string $key): string
    {
        return mb_substr((string) preg_replace('/[^\p{L}\p{N}_.\- ]/u', '?', mb_convert_encoding($key, 'UTF-8', 'UTF-8')), 0, 40);
    }
}
