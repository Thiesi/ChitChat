<?php

declare(strict_types=1);

namespace ChitChat\Tests\Unit;

use ChitChat\Tests\Support\HarbourTheme;
use ChitChat\Theme\Package\ThemePackageValidator;
use ChitChat\Theme\Storage\StoredFile;
use ChitChat\Theme\Storage\StoredPackage;
use ChitChat\Theme\Storage\StoredTheme;
use ChitChat\Theme\Storage\ThemeManifest;
use ChitChat\Theme\Storage\ThemeService;
use ChitChat\Theme\Storage\ThemeStylesheet;
use PHPUnit\Framework\TestCase;

/** A validated package turned into what is stored, and back into a package (#462 PR 4). */
final class ThemeManifestTest extends TestCase
{
    protected function setUp(): void
    {
        if (!ThemePackageValidator::available()) {
            self::markTestSkipped('Theme packages need the zip and intl extensions and GD with PNG and WebP.');
        }
    }

    public function testTheStoredManifestIsTheValidatedValuesInThePackageFormat(): void
    {
        $stored = ThemeManifest::fromPackage(ThemePackageValidator::validate(HarbourTheme::zip()));

        self::assertEquals(HarbourTheme::manifest()['colors'], $stored->manifest['colors']);
        self::assertSame(array_slice(ThemePackageValidator::ROLES, 0, 3), array_slice(array_keys($stored->manifest['colors']['dark']), 0, 3), 'Roles in a fixed order.');
        self::assertSame(['font' => 'display', 'weight' => 700, 'case' => 'uppercase', 'tracking' => 0.04], $stored->manifest['type']['display']);
        self::assertSame([100, 900], $stored->manifest['fonts'][1]['files'][0]['weight']);
        self::assertSame('images/mark.png', $stored->manifest['header']['mark'], 'The mark is stored under a fixed name.');
        // Fonts 1–4 in manifest order, licences 1–3 by font.
        self::assertSame(
            ['font 1 fonts/harbour-sans-600.woff2', 'font 2 fonts/harbour-sans-700.woff2', 'license 1 fonts/ofl-harbour-sans.txt',
                'font 3 fonts/harbour-text-variable.woff2', 'license 2 fonts/ofl-harbour-text.txt',
                'font 4 fonts/harbour-mono-400.woff2', 'license 3 licenses/ofl-harbour-mono.txt'],
            array_map(static fn (StoredFile $file): string => "{$file->kind} {$file->ordinal} {$file->path}", $stored->files),
        );
        self::assertNotNull($stored->markPng);
        self::assertSame("\x89PNG", substr($stored->markPng, 0, 4));
    }

    public function testTheStoredManifestReadsBackAndRebuildsAPackageThatValidatesAgain(): void
    {
        $stored = ThemeManifest::fromPackage(ThemePackageValidator::validate(HarbourTheme::zip()));
        $manifest = json_decode(StoredPackage::json($stored->manifest), true);
        self::assertIsArray($manifest);
        $theme = StoredTheme::read($stored->revision, $manifest, true);
        self::assertSame([['ordinal' => 3, 'min' => 100, 'max' => 900]], $theme->fonts[1]['files']);

        $files = [];
        foreach ($stored->files as $file) {
            $files[$file->path] = $file->bytes;
        }
        $files[$stored->manifest['header']['mark']] = (string) $stored->markPng;
        $again = ThemeManifest::fromPackage(ThemePackageValidator::validate(HarbourTheme::zip($stored->manifest, $files)));

        self::assertSame($stored->revision, $again->revision, 'A rebuilt package is the same theme.');
    }

    public function testTheUploadPolicySaysWhyUploadIsUnavailable(): void
    {
        self::assertSame(['enabled' => true, 'reason' => null, 'max_bytes' => 4194304], ThemeService::uploadPolicy(true, 4194304));
        self::assertSame(['enabled' => false, 'reason' => 'extensions', 'max_bytes' => 4194304], ThemeService::uploadPolicy(false, 4194304));
        self::assertSame(['enabled' => false, 'reason' => 'upload_limit', 'max_bytes' => 0], ThemeService::uploadPolicy(true, 0));
        self::assertSame(['enabled' => false, 'reason' => 'extensions', 'max_bytes' => 0], ThemeService::uploadPolicy(false, -1), 'Missing extensions come first.');
    }

    public function testAWebpMarkIsStoredAsPngUnderAPngName(): void
    {
        $manifest = HarbourTheme::manifest();
        $manifest['header']['mark'] = 'images/harbour-mark.webp';
        $files = HarbourTheme::files();
        unset($files['images/harbour-mark.png']);
        $files['images/harbour-mark.webp'] = HarbourTheme::mark(format: 'webp');

        $stored = ThemeManifest::fromPackage(ThemePackageValidator::validate(HarbourTheme::zip($manifest, $files)));

        self::assertSame('images/mark.png', $stored->manifest['header']['mark']);
        self::assertSame("\x89PNG", substr((string) $stored->markPng, 0, 4));
    }

    public function testAHeaderFrameIsStoredInAFixedOrderAndComesBackTheSame(): void
    {
        $manifest = HarbourTheme::manifest();
        // Written in another order than the stored one.
        $manifest['header']['frame'] = ['narrow' => ['mark_height' => 40, 'max_width' => 600], 'top' => 12, 'padding' => 24, 'width' => 1120];
        $stored = ThemeManifest::fromPackage(ThemePackageValidator::validate(HarbourTheme::zip($manifest)));

        self::assertSame(HarbourTheme::FRAME, $stored->manifest['header']['frame']);
        // The frame is part of the theme: with it, the theme is another revision.
        self::assertNotSame(ThemeManifest::fromPackage(ThemePackageValidator::validate(HarbourTheme::zip()))->revision, $stored->revision);

        $read = json_decode(StoredPackage::json($stored->manifest), true);
        self::assertIsArray($read);
        $frame = StoredTheme::read($stored->revision, $read, true)->header?->frame;
        self::assertSame([1120, 24, 12, 600, 40], [$frame?->width, $frame?->padding, $frame?->top, $frame?->narrowMaxWidth, $frame?->narrowMarkHeight]);

        // A package rebuilt from what is stored, as a download is, is the same theme.
        $files = [];
        foreach ($stored->files as $file) {
            $files[$file->path] = $file->bytes;
        }
        $files[$stored->manifest['header']['mark']] = (string) $stored->markPng;
        self::assertSame($stored->revision, ThemeManifest::fromPackage(ThemePackageValidator::validate(HarbourTheme::zip($stored->manifest, $files)))->revision);

        // Without the narrow part there is none in what is stored.
        unset($manifest['header']['frame']['narrow']);
        self::assertSame(['width' => 1120, 'padding' => 24, 'top' => 12],
            ThemeManifest::fromPackage(ThemePackageValidator::validate(HarbourTheme::zip($manifest)))->manifest['header']['frame']);
    }

    public function testTheRevisionAddressesTheContent(): void
    {
        $first = ThemeManifest::fromPackage(ThemePackageValidator::validate(HarbourTheme::zip()));
        $same = ThemeManifest::fromPackage(ThemePackageValidator::validate(HarbourTheme::zip()));
        $files = HarbourTheme::files();
        $files['fonts/harbour-mono-400.woff2'] = HarbourTheme::woff2(9);
        $otherFont = ThemeManifest::fromPackage(ThemePackageValidator::validate(HarbourTheme::zip(HarbourTheme::manifest(), $files)));
        $manifest = HarbourTheme::manifest();
        $manifest['version'] = '2026.12.2';
        $otherVersion = ThemeManifest::fromPackage(ThemePackageValidator::validate(HarbourTheme::zip($manifest)));

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}\z/', $first->revision);
        self::assertSame($first->revision, $same->revision);
        self::assertNotSame($first->revision, $otherFont->revision);
        self::assertNotSame($first->revision, $otherVersion->revision);
    }

    public function testKeyOrderInThePackageDoesNotChangeTheRevision(): void
    {
        $manifest = HarbourTheme::manifest();
        $manifest['colors']['dark'] = array_reverse($manifest['colors']['dark'], true);
        $manifest['shape'] = array_reverse($manifest['shape'], true);
        $manifest['type'] = array_reverse($manifest['type'], true);

        self::assertSame(
            ThemeManifest::fromPackage(ThemePackageValidator::validate(HarbourTheme::zip()))->revision,
            ThemeManifest::fromPackage(ThemePackageValidator::validate(HarbourTheme::zip(array_reverse($manifest, true))))->revision,
        );
    }

    public function testAFileSharedByTwoFontsIsStoredOnceAndBothUseIt(): void
    {
        // One OFL for a regular and an italic font, and a font file used by both (#478 review).
        $manifest = HarbourTheme::manifest();
        $manifest['fonts'][1]['license'] = $manifest['fonts'][0]['license'];
        $manifest['fonts'][1]['files'][] = ['file' => 'fonts/harbour-sans-700.woff2', 'weight' => 800];
        $files = HarbourTheme::files();
        unset($files['fonts/ofl-harbour-text.txt']);

        $stored = ThemeManifest::fromPackage(ThemePackageValidator::validate(HarbourTheme::zip($manifest, $files)));

        self::assertSame(
            ['font 1 fonts/harbour-sans-600.woff2', 'font 2 fonts/harbour-sans-700.woff2', 'license 1 fonts/ofl-harbour-sans.txt',
                'font 3 fonts/harbour-text-variable.woff2', 'font 4 fonts/harbour-mono-400.woff2', 'license 2 licenses/ofl-harbour-mono.txt'],
            array_map(static fn (StoredFile $file): string => "{$file->kind} {$file->ordinal} {$file->path}", $stored->files),
        );
        $theme = StoredTheme::read($stored->revision, $stored->manifest, true);
        self::assertSame([['ordinal' => 3, 'min' => 100, 'max' => 900], ['ordinal' => 2, 'min' => 800, 'max' => 800]], $theme->fonts[1]['files']);
        self::assertSame([1, 1, 2], array_column($theme->fonts, 'license'));
        $css = ThemeStylesheet::render($theme);
        self::assertSame(2, substr_count($css, '&file=2")'), 'Both fonts load the shared file.');
        self::assertStringNotContainsString('&file=5', $css);
    }

    public function testAPackageWithoutOptionalPartsStoresNoFilesAndNoMark(): void
    {
        $manifest = HarbourTheme::manifest();
        unset($manifest['type'], $manifest['fonts'], $manifest['shape'], $manifest['header'], $manifest['footer'], $manifest['sign_in'], $manifest['about']);

        $stored = ThemeManifest::fromPackage(ThemePackageValidator::validate(HarbourTheme::zip($manifest, [])));

        self::assertSame([], $stored->files);
        self::assertNull($stored->markPng);
        self::assertSame(['format', 'name', 'version', 'modes', 'colors', 'switches'], array_keys($stored->manifest));
        self::assertNull(StoredTheme::read($stored->revision, $stored->manifest, false)->header);
    }
}
