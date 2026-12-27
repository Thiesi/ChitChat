<?php

declare(strict_types=1);
namespace ChitChat\Theme\Storage;

use ChitChat\Theme\Package\ThemePackage;
use ChitChat\Theme\Package\ThemePackageLimits;
use ChitChat\Theme\Package\ThemePackageValidator;
use ChitChat\Theme\ThemeLink;

/**
 * Turns a validated package into what is stored (#462 PR 4): the manifest re-serialised from
 * the parsed values in the package format, the font and licence files in manifest order, and
 * the re-encoded mark. Nothing is copied from the uploaded theme.json text.
 *
 * Each file is stored once and numbered by first use in the manifest: font files 1–6 across
 * the fonts, licences 1–3 (one OFL for a regular and an italic font is common). StoredTheme
 * numbers them the same way when it reads the manifest back, so the served addresses carry
 * those numbers and never a name from the package. The mark is always PNG after re-encoding,
 * stored under the fixed name images/mark.png, which the download uses too.
 *
 * Keys are written in a fixed order (modes, colour roles, type roles, radii, frame), so the revision
 * depends on the values only: the stored jsonb hands keys back in its own order, and a package
 * downloaded from it must come back as the same revision.
 */
final class ThemeManifest
{
    /** Where the re-encoded mark is, in the stored manifest and in a downloaded package. */
    public const MARK_PATH = 'images/mark.png';
    private const TYPE_ROLES = ['body', 'display', 'control', 'machine'];
    private const RADII = ['radius-1', 'radius-2', 'radius-field', 'radius-bubble', 'radius-sheet', 'radius-pill'];

    private function __construct()
    {
    }

    public static function fromPackage(ThemePackage $package): StoredPackage
    {
        $manifest = ['format' => ThemePackageLimits::FORMAT, 'name' => $package->name, 'version' => $package->version];
        if ($package->about !== null) {
            $manifest['about'] = $package->about;
        }
        $manifest['modes'] = array_values(array_intersect(ThemePackageValidator::MODES, $package->modes));
        $manifest['colors'] = [];
        foreach ($manifest['modes'] as $mode) {
            $manifest['colors'][$mode] = array_intersect_key(array_flip(ThemePackageValidator::ROLES), $package->colors[$mode]);
            foreach ($manifest['colors'][$mode] as $role => $_) {
                $manifest['colors'][$mode][$role] = $package->colors[$mode][$role];
            }
        }
        if ($package->type !== []) {
            $manifest['type'] = [];
            foreach (array_intersect_key(array_flip(self::TYPE_ROLES), $package->type) as $role => $_) {
                $value = $package->type[$role];
                $manifest['type'][$role] = array_filter(
                    ['font' => $value->font, 'weight' => $value->weight, 'case' => $value->case, 'tracking' => $value->tracking],
                    static fn (mixed $part): bool => $part !== null,
                );
            }
        }
        $files = [];
        if ($package->fonts !== []) {
            $manifest['fonts'] = [];
            $fontFiles = [];
            $licences = [];
            foreach ($package->fonts as $font) {
                $entries = [];
                foreach ($font->files as $file) {
                    if (!isset($fontFiles[$file->path])) {
                        $fontFiles[$file->path] = count($fontFiles) + 1;
                        $files[] = new StoredFile('font', $fontFiles[$file->path], $file->path, $file->bytes);
                    }
                    $entries[] = ['file' => $file->path, 'weight' => $file->minWeight === $file->maxWeight ? $file->minWeight : [$file->minWeight, $file->maxWeight]];
                }
                if (!isset($licences[$font->licensePath])) {
                    $licences[$font->licensePath] = count($licences) + 1;
                    $files[] = new StoredFile('license', $licences[$font->licensePath], $font->licensePath, $font->license);
                }
                $manifest['fonts'][] = ['id' => $font->id, 'family' => $font->family, 'fallback' => $font->fallback,
                    'files' => $entries, 'license' => $font->licensePath];
            }
        }
        if ($package->shape !== []) {
            $manifest['shape'] = [];
            foreach (array_intersect_key(array_flip(self::RADII), $package->shape) as $radius => $_) {
                $manifest['shape'][$radius] = $package->shape[$radius];
            }
        }
        $switches = $package->switches;
        $manifest['switches'] = ['presence_style' => $switches->presenceStyle, 'warm_glow' => $switches->warmGlow,
            'sign_in_illustration' => $switches->signInIllustration, 'panel_shadows' => $switches->panelShadows];
        if ($package->header !== null) {
            $header = $package->header;
            $manifest['header'] = ['mark' => self::MARK_PATH, 'alt' => $header->alt, 'href' => $header->href];
            if ($header->link !== null) {
                $manifest['header']['link'] = self::link($header->link);
            }
            if ($header->frame !== null) {
                $frame = $header->frame;
                $manifest['header']['frame'] = ['width' => $frame->width, 'padding' => $frame->padding, 'top' => $frame->top];
                if ($frame->narrowMaxWidth !== null && $frame->narrowMarkHeight !== null) {
                    $manifest['header']['frame']['narrow'] = ['max_width' => $frame->narrowMaxWidth, 'mark_height' => $frame->narrowMarkHeight];
                }
            }
        }
        if ($package->footer !== null) {
            $footer = $package->footer;
            $manifest['footer'] = ['lead' => $footer->lead, 'parent' => self::link($footer->parent)];
            if ($footer->note !== null) {
                $manifest['footer']['note'] = $footer->note;
            }
            if ($footer->links !== []) {
                $manifest['footer']['links'] = array_map(self::link(...), $footer->links);
            }
        }
        if ($package->signInEyebrow !== null) {
            $manifest['sign_in'] = ['eyebrow' => $package->signInEyebrow];
        }

        return new StoredPackage($manifest, $files, $package->header !== null ? $package->markPng : null);
    }

    /** @return array{label: string, href: string, lang?: string} */
    private static function link(ThemeLink $link): array
    {
        return ['label' => $link->label, 'href' => $link->href] + ($link->lang !== null ? ['lang' => $link->lang] : []);
    }
}
