<?php

declare(strict_types=1);

use ChitChat\Theme\Package\ThemeContrast;
use ChitChat\Theme\Package\ThemePackage;
use ChitChat\Theme\Package\ThemePackageLimits;
use ChitChat\Theme\Package\ThemePackageRefused;
use ChitChat\Theme\Package\ThemePackageValidator;
use ChitChat\Tests\Support\TestScratch;
use ChitChat\Theme\Package\ThemeProblem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * #462 PR 3: the theme package validator. Every package here is built in the test from the
 * spec's fictional "Harbour" theme; no real brand appears. One test per refusal class, plus a
 * complete valid package.
 */
final class ThemePackageValidatorTest extends TestCase
{
    private const HARBOUR_DARK = [
        'ground' => '#0b0d10', 'surface' => '#14171c', 'raised' => '#1c2027', 'line' => '#2a2f38',
        'field-line' => '#6f7785', 'text' => '#d8dde5', 'text-muted' => '#99a2b0',
        'signature' => '#8fb3d9', 'on-signature' => '#0a0f16', 'signature-text' => '#8fb3d9', 'signature-hover' => '#adc7e4',
        'outgoing' => '#1c2836', 'on-outgoing' => '#d8dde5',
        'presence' => '#4cc38a', 'presence-text' => '#8fb3d9', 'presence-wash' => '#1b2532',
        'live' => '#4cc38a', 'mention' => '#8fb3d9', 'mention-text' => '#8fb3d9', 'mention-wash' => '#1b2532',
        'unsure-line' => '#e3b341', 'warning' => '#e3b341', 'error' => '#e3b341', 'steward' => '#d8dde5',
        'accent-stripe' => '#2f81f7',
    ];

    protected function setUp(): void
    {
        if (!ThemePackageValidator::available()) {
            self::markTestSkipped('Theme packages need the zip and intl extensions and GD with PNG and WebP.');
        }
    }

    // ---- the valid package -----------------------------------------------------------------

    public function testTheHarbourPackageIsAcceptedAndParsedIntoTypedValues(): void
    {
        $package = ThemePackageValidator::validate(self::zip(self::manifest(), self::files()));

        self::assertSame('Harbour', $package->name);
        self::assertSame('2026.12.1', $package->version);
        self::assertSame(['dark'], $package->modes);
        self::assertSame('#0b0d10', $package->colors['dark']['ground']);
        self::assertSame('lamp', $package->switches->presenceStyle);
        self::assertFalse($package->switches->warmGlow);
        self::assertSame('display', $package->type['display']->font);
        self::assertSame('uppercase', $package->type['display']->case);
        self::assertSame(0.04, $package->type['display']->tracking);
        self::assertSame(['display', 'body', 'mono'], array_map(static fn ($font) => $font->id, $package->fonts));
        self::assertSame([100, 900], [$package->fonts[1]->files[0]->minWeight, $package->fonts[1]->files[0]->maxWeight]);
        self::assertSame('pill', $package->shape['radius-pill']);
        self::assertSame(0.125, $package->shape['radius-bubble']);
        self::assertSame('Programme', $package->header?->link?->label);
        self::assertSame('images/harbour-mark.png', $package->header?->mark);
        self::assertSame('de', $package->footer?->links[0]->lang);
        self::assertSame('Pier 2 · Blue quay · Chat', $package->signInEyebrow);
        // The mark is re-encoded: a PNG of the same size, not the uploaded bytes.
        self::assertNotNull($package->markPng);
        self::assertStringStartsWith("\x89PNG", $package->markPng);
        self::assertSame([300, 100], array_slice((array) getimagesizefromstring($package->markPng), 0, 2));
    }

    public function testOptionalPartsMayBeLeftOutAndAColourIsLowerCased(): void
    {
        $manifest = self::manifest();
        unset($manifest['type'], $manifest['fonts'], $manifest['shape'], $manifest['switches'], $manifest['header'], $manifest['footer'], $manifest['sign_in'], $manifest['about']);
        unset($manifest['colors']['dark']['accent-stripe']);
        $manifest['colors']['dark']['ground'] = '#0B0D10';

        $package = ThemePackageValidator::validate(self::zip($manifest, []));

        self::assertSame('#0b0d10', $package->colors['dark']['ground']);
        self::assertArrayNotHasKey('accent-stripe', $package->colors['dark']);
        self::assertNull($package->header);
        self::assertSame('ring', $package->switches->presenceStyle);
    }

    public function testTextIsNormalisedToNfcAndTrimmed(): void
    {
        $manifest = self::manifest();
        $manifest['name'] = "  Harbour Cafe\u{0301} ";
        $manifest['sign_in']['eyebrow'] = "\u{00A0}Pier 2\u{00A0}";

        $package = ThemePackageValidator::validate(self::zip($manifest, self::files()));

        self::assertSame("Harbour Caf\u{00E9}", $package->name);
        self::assertSame('Pier 2', $package->signInEyebrow);
    }

    public function testALightAndDarkThemeNeedsBothSets(): void
    {
        $manifest = self::manifest();
        $manifest['modes'] = ['light', 'dark'];

        self::assertProblems($manifest, self::files(), ['colors.light' => 'is required']);
    }

    // ---- refusals: the archive --------------------------------------------------------------

    public function testSomethingThatIsNotAZipIsRefused(): void
    {
        self::assertRefusedBytes('not a zip at all', ['archive' => 'is not a readable ZIP file']);
    }

    public function testAnArchiveOverFourMegabytesIsRefusedBeforeItIsOpened(): void
    {
        self::assertRefusedBytes(str_repeat('x', 4 * 1024 * 1024 + 1), ['archive' => 'must be at most 4 MB']);
    }

    public function testMoreThanSixteenEntriesAreRefused(): void
    {
        $files = self::files();
        for ($i = 0; $i < 12; ++$i) {
            $files["licenses/extra-{$i}.txt"] = 'x';
        }

        self::assertProblems(self::manifest(), $files, ['archive' => 'must have at most 16 entries']);
    }

    public function testAMissingManifestIsRefused(): void
    {
        $zip = self::zip(null, ['licenses/a.txt' => 'x']);

        self::assertRefusedBytes($zip, ['archive: theme.json' => 'is missing; it must be at the top of the ZIP']);
    }

    /** @return iterable<string, array{string}> */
    public static function badNames(): iterable
    {
        yield 'parent directory' => ['../theme-escape.txt'];
        yield 'absolute' => ['/licenses/a.txt'];
        yield 'upper case' => ['licenses/A.txt'];
        yield 'two levels' => ['fonts/sub/a.woff2'];
        yield 'hidden file' => ['licenses/.hidden.txt'];
        yield 'other folder' => ['other/a.txt'];
        yield 'macOS resource fork' => ['__MACOSX/._theme.json'];
        yield 'file at the root' => ['readme.txt'];
        yield 'backslash' => ['licenses\\a.txt'];
        yield 'dot dot inside' => ['licenses/a..txt'];
    }

    #[DataProvider('badNames')]
    public function testANameOutsideTheAllowedLayoutIsRefused(string $name): void
    {
        $problems = self::problemsFor(self::zip(self::manifest(), self::files() + [$name => 'x']));

        self::assertContains('archive: ' . $name, array_keys($problems), implode("\n", array_map('strval', array_values($problems))));
    }

    public function testAFileTypeOutsideItsFolderIsRefused(): void
    {
        $problems = self::problemsFor(self::zip(self::manifest(), self::files() + ['images/notes.txt' => 'x', 'fonts/tool.exe' => 'x']));

        self::assertStringContainsString("isn't allowed there", $problems['archive: images/notes.txt']->message);
        self::assertStringContainsString("isn't allowed there", $problems['archive: fonts/tool.exe']->message);
    }

    public function testNamesThatDifferOnlyInCaseAreRefused(): void
    {
        // Written as a.txt and b.txt, then b renamed to A in the bytes (libzip would refuse to write it).
        $zip = self::zip(self::manifest(), self::files() + ['licenses/a.txt' => 'one', 'licenses/b.txt' => 'two']);
        $zip = str_replace('licenses/b.txt', 'licenses/A.txt', $zip);

        self::assertSame('appears more than once', self::problemsFor($zip)['archive: licenses/A.txt']->message);
    }

    public function testTwoEntriesWithTheSameNameAreRefused(): void
    {
        // libzip's consistency check refuses the archive outright.
        $zip = self::zip(self::manifest(), self::files() + ['licenses/a.txt' => 'one', 'licenses/b.txt' => 'two']);
        $zip = str_replace('licenses/b.txt', 'licenses/a.txt', $zip);

        self::assertRefusedBytes($zip, ['archive' => 'is not a readable ZIP file']);
    }

    public function testASymlinkEntryIsRefused(): void
    {
        $zip = self::zip(self::manifest(), self::files() + ['licenses/link.txt' => '/etc/passwd'], static function (ZipArchive $archive): void {
            $archive->setExternalAttributesName('licenses/link.txt', ZipArchive::OPSYS_UNIX, 0o120777 << 16);
        });

        self::assertSame('must be a regular file, not a link or other special file', self::problemsFor($zip)['archive: licenses/link.txt']->message);
    }

    public function testAnEncryptedEntryIsRefused(): void
    {
        if (!defined('ZipArchive::EM_AES_256') || !ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256)) {
            self::markTestSkipped('This libzip cannot write encrypted entries.');
        }
        $zip = self::zip(self::manifest(), self::files() + ['licenses/secret.txt' => 'x'], static function (ZipArchive $archive): void {
            $archive->setEncryptionName('licenses/secret.txt', ZipArchive::EM_AES_256, 'password');
        });

        self::assertSame('must not be encrypted', self::problemsFor($zip)['archive: licenses/secret.txt']->message);
    }

    public function testAnUnsupportedCompressionMethodIsRefused(): void
    {
        if (!ZipArchive::isCompressionMethodSupported(ZipArchive::CM_BZIP2)) {
            self::markTestSkipped('This libzip cannot write bzip2 entries.');
        }
        $zip = self::zip(self::manifest(), self::files() + ['licenses/packed.txt' => 'x'], static function (ZipArchive $archive): void {
            $archive->setCompressionName('licenses/packed.txt', ZipArchive::CM_BZIP2);
        });

        self::assertSame('uses an unsupported compression method', self::problemsFor($zip)['archive: licenses/packed.txt']->message);
    }

    public function testAFileOverItsCapIsRefused(): void
    {
        $zip = self::zip(self::manifest(), self::files() + ['licenses/long.txt' => str_repeat('a', 100 * 1024 + 1)]);

        self::assertSame('must be at most 100 KB', self::problemsFor($zip)['archive: licenses/long.txt']->message);
    }

    public function testADeclaredSizeThatLiesCannotGetPastTheCap(): void
    {
        // A deflated 200 KB licence whose ZIP headers claim 10 bytes: the declared size passes the
        // early check, and the read, capped at 100 KB + 1, refuses it without inflating further.
        $big = str_repeat('a', 200 * 1024);
        $zip = self::zip(self::manifest(), self::files() + ['licenses/liar.txt' => $big]);
        $zip = self::patchDeclaredSize($zip, 'licenses/liar.txt', strlen($big), 10);

        self::assertSame('must be at most 100 KB', self::problemsFor($zip)['archive: licenses/liar.txt']->message);
    }

    public function testAFileTheManifestDoesNotNameIsRefused(): void
    {
        self::assertProblems(self::manifest(), self::files() + ['images/spare.png' => self::mark()], [
            'archive: images/spare.png' => 'is not named in theme.json; remove it from the ZIP',
        ]);
    }

    public function testAReferenceToAMissingFileIsRefused(): void
    {
        $files = self::files();
        unset($files['images/harbour-mark.png']);

        self::assertProblems(self::manifest(), $files, ['header.mark' => "names a file that isn't in the package"]);
    }

    // ---- refusals: theme.json ---------------------------------------------------------------

    public function testInvalidJsonIsRefused(): void
    {
        $zip = self::zip(null, ['theme.json' => '{"format": 1,']);

        self::assertStringStartsWith('is not valid JSON', self::problemsFor($zip)['theme.json']->message);
    }

    public function testJsonNestedDeeperThanTheFormatIsRefused(): void
    {
        $zip = self::zip(null, ['theme.json' => str_repeat('[', 20) . str_repeat(']', 20)]);

        self::assertStringStartsWith('is not valid JSON', self::problemsFor($zip)['theme.json']->message);
    }

    public function testUnknownKeysAreRefusedAtEveryLevel(): void
    {
        $manifest = self::manifest();
        $manifest['colour'] = 'typo';
        $manifest['header']['tooltip'] = 'x';
        $manifest['colors']['dark']['hue-0'] = '#000000';
        $manifest['fonts'][0]['files'][0]['style'] = 'italic';
        $manifest['switches']['confetti'] = true;

        self::assertProblems($manifest, self::files(), [
            'colour' => 'is not a known key',
            'header.tooltip' => 'is not a known key',
            'colors.dark.hue-0' => 'is not a known key',
            'fonts[0].files[0].style' => 'is not a known key',
            'switches.confetti' => 'is not a known key',
        ]);
    }

    public function testRequiredKeysAndTheFormatVersionAreChecked(): void
    {
        $manifest = self::manifest();
        $manifest['format'] = 2;
        unset($manifest['version'], $manifest['colors']['dark']['text-muted'], $manifest['header']['alt']);

        self::assertProblems($manifest, self::files(), [
            'format' => 'must be 1; this version of ChitChat reads no other',
            'version' => 'is required',
            'colors.dark.text-muted' => 'is required',
            'header.alt' => 'is required',
        ]);
    }

    /** @return iterable<string, array{mixed}> */
    public static function badModes(): iterable
    {
        yield 'empty' => [[]];
        yield 'unknown' => [['dim']];
        yield 'twice' => [['dark', 'dark']];
        yield 'not a list' => ['dark'];
    }

    #[DataProvider('badModes')]
    public function testModesMustBeLightAndOrDark(mixed $modes): void
    {
        $manifest = self::manifest();
        $manifest['modes'] = $modes;

        self::assertProblems($manifest, self::files(), ['modes' => 'must be ["dark"], ["light"] or ["light", "dark"]'], partial: true);
    }

    public function testATrailingNewlineIsNeverAcceptedByAPattern(): void
    {
        // $ also matches before a final newline; every pattern ends in \z (security review of #475).
        $manifest = self::manifest();
        $manifest['colors']['dark']['text'] = "#d8dde5\n";
        $manifest['fonts'][2]['id'] = "mono\n";
        $manifest['footer']['links'][0]['lang'] = "de\n";

        self::assertProblems($manifest, self::files(), [
            'colors.dark.text' => 'must be a colour written #rrggbb',
            'fonts[2].id' => 'must be a short lower-case name such as "display"',
            'footer.links[0].lang' => 'must be a language tag such as "de" or "en-GB"',
        ], partial: true);
        self::assertArrayHasKey('archive: licenses/a.txt?', self::problemsFor(self::zip(self::manifest(), self::files() + ["licenses/a.txt\n" => 'x'])));
    }

    public function testNullIsNeverAnUnsetValue(): void
    {
        $manifest = self::manifest();
        $manifest['about'] = null;
        $manifest['type']['body']['weight'] = null;
        $manifest['switches']['warm_glow'] = null;

        self::assertProblems($manifest, self::files(), [
            'about' => 'must not be null; leave the key out instead',
            'type.body.weight' => 'must not be null; leave the key out instead',
            'switches.warm_glow' => 'must not be null; leave the key out instead',
        ]);
    }

    public function testARefusalListsAtMostFiftyProblemsThenHowManyMore(): void
    {
        $manifest = self::manifest();
        for ($i = 0; $i < 60; ++$i) {
            $manifest["typo{$i}"] = true;
        }

        $problems = self::problemsFor(self::zip($manifest, self::files()), all: true);

        self::assertCount(51, $problems);
        self::assertSame('theme package: and 10 more problems', (string) $problems[50]);
    }

    public function testColoursAreHexOnlyAndOnlyForDeclaredModes(): void
    {
        $manifest = self::manifest();
        $manifest['colors']['dark']['text'] = 'red';
        $manifest['colors']['dark']['line'] = '#abc';
        $manifest['colors']['light'] = self::HARBOUR_DARK;

        self::assertProblems($manifest, self::files(), [
            'colors.dark.text' => 'must be a colour written #rrggbb',
            'colors.dark.line' => 'must be a colour written #rrggbb',
            'colors.light' => "is a mode the theme doesn't declare in modes",
        ]);
    }

    public function testNumbersAndChoicesAreRangeChecked(): void
    {
        $manifest = self::manifest();
        $manifest['type']['body']['weight'] = 450;
        $manifest['type']['display']['tracking'] = 0.3;
        $manifest['type']['control']['case'] = 'lowercase';
        $manifest['shape']['radius-1'] = 3;
        $manifest['shape']['radius-2'] = 'pill';
        $manifest['switches']['presence_style'] = 'beacon';
        $manifest['switches']['warm_glow'] = 'no';
        $manifest['fonts'][0]['fallback'] = 'cursive';
        $manifest['fonts'][0]['files'][0]['weight'] = 1000;

        self::assertProblems($manifest, self::files(), [
            'type.body.weight' => 'must be a weight from 100 to 900 in steps of 100',
            'type.display.tracking' => 'must be a number from -0.05 to 0.2 (em)',
            'type.control.case' => 'must be none or uppercase',
            'shape.radius-1' => 'must be a number of rem from 0 to 2',
            'shape.radius-2' => 'must be a number of rem from 0 to 2',
            'switches.presence_style' => 'must be ring or lamp',
            'switches.warm_glow' => 'must be true or false',
            'fonts[0].fallback' => 'must be sans-serif, serif or monospace',
            'fonts[0].files[0].weight' => 'must be a weight from 100 to 900 in steps of 100, or a [min, max] range of them',
        ], partial: true);
    }

    public function testAHeaderFrameIsParsedIntoWholePixels(): void
    {
        $manifest = self::manifest();
        $manifest['header']['frame'] = ['width' => 1120, 'padding' => 24, 'top' => 12, 'narrow' => ['max_width' => 600, 'mark_height' => 40]];
        $frame = ThemePackageValidator::validate(self::zip($manifest, self::files()))->header?->frame;

        self::assertNotNull($frame);
        self::assertSame([1120, 24, 12, 600, 40], [$frame->width, $frame->padding, $frame->top, $frame->narrowMaxWidth, $frame->narrowMarkHeight]);

        // The narrow part is optional, and so is the frame: without one the bar keeps ChitChat's layout.
        unset($manifest['header']['frame']['narrow']);
        $wide = ThemePackageValidator::validate(self::zip($manifest, self::files()))->header?->frame;
        self::assertSame([1120, null, null], [$wide?->width, $wide?->narrowMaxWidth, $wide?->narrowMarkHeight]);
        self::assertNull(ThemePackageValidator::validate(self::zip(self::manifest(), self::files()))->header?->frame);
    }

    public function testAHeaderFrameIsRangeCheckedInWholePixels(): void
    {
        $manifest = self::manifest();
        $manifest['header']['frame'] = ['width' => 600, 'padding' => 24.5, 'top' => '12', 'height' => 72, 'narrow' => ['max_width' => 2000, 'mark_height' => 24]];
        self::assertProblems($manifest, self::files(), [
            'header.frame.width' => 'must be a whole number of pixels from 640 to 2560',
            'header.frame.padding' => 'must be a whole number of pixels from 8 to 64',
            'header.frame.top' => 'must be a whole number of pixels from 8 to 24',
            'header.frame.height' => 'is not a known key',
            'header.frame.narrow.max_width' => 'must be a whole number of pixels from 320 to 1024',
            'header.frame.narrow.mark_height' => 'must be a whole number of pixels from 32 to 48',
        ]);

        $manifest['header']['frame'] = ['width' => 1120, 'narrow' => ['max_width' => 600, 'min_width' => 320]];
        self::assertProblems($manifest, self::files(), [
            'header.frame.padding' => 'is required',
            'header.frame.top' => 'is required',
            'header.frame.narrow.min_width' => 'is not a known key',
            'header.frame.narrow.mark_height' => 'is required',
        ]);

        $manifest['header']['frame'] = [1120, 24, 12];
        self::assertProblems($manifest, self::files(), ['header.frame' => 'must be an object']);
    }

    /** @return iterable<string, array{array<string, mixed>, ?string}> a frame, and the key refused (null: accepted) */
    public static function frameBounds(): iterable
    {
        $frame = ['width' => 1120, 'padding' => 24, 'top' => 12, 'narrow' => ['max_width' => 600, 'mark_height' => 40]];
        $with = static function (string $key, mixed $value) use ($frame): array {
            if (str_starts_with($key, 'narrow.')) {
                $frame['narrow'][substr($key, 7)] = $value;
            } else {
                $frame[$key] = $value;
            }

            return $frame;
        };
        foreach (['width' => [640, 2560], 'padding' => [8, 64], 'top' => [8, 24], 'narrow.max_width' => [320, 1024], 'narrow.mark_height' => [32, 48]] as $key => [$min, $max]) {
            yield "{$key} at its least" => [$with($key, $min), null];
            yield "{$key} at its most" => [$with($key, $max), null];
            yield "{$key} one below" => [$with($key, $min - 1), $key];
            yield "{$key} one above" => [$with($key, $max + 1), $key];
        }
        // Whole numbers only: 1120.0 is a float in JSON, and nothing is ever cast.
        yield 'a float that is whole' => [$with('width', 1120.0), 'width'];
        yield 'an exponent' => [$with('width', 1.12e3), 'width'];
        yield 'a numeric string' => [$with('padding', '24'), 'padding'];
        yield 'true' => [$with('top', true), 'top'];
        yield 'a negative number' => [$with('top', -12), 'top'];
        yield 'a list' => [$with('narrow.mark_height', [40]), 'narrow.mark_height'];
    }

    /** @param array<string, mixed> $frame */
    #[DataProvider('frameBounds')]
    public function testEachFrameValueIsHeldToItsRange(array $frame, ?string $refused): void
    {
        $manifest = self::manifest();
        $manifest['header']['frame'] = $frame;
        $zip = self::zip($manifest, self::files());
        if ($refused === null) {
            self::assertNotNull(ThemePackageValidator::validate($zip)->header?->frame);

            return;
        }
        self::assertSame(['header.frame.' . $refused], array_keys(self::problemsFor($zip)));
    }

    // ---- refusals: text ---------------------------------------------------------------------

    public function testTheHeaderLinkLabelIsCappedAtTwentyFourCharacters(): void
    {
        $manifest = self::manifest();
        $manifest['header']['link']['label'] = 'Programme and timetables';
        self::assertSame('Programme and timetables', ThemePackageValidator::validate(self::zip($manifest, self::files()))->header?->link?->label);

        $manifest['header']['link']['label'] = 'Programme and timetables!';
        self::assertProblems($manifest, self::files(), ['header.link.label' => 'must be at most 24 characters']);
    }

    public function testTextLengthsAreChecked(): void
    {
        $manifest = self::manifest();
        $manifest['name'] = str_repeat('H', 41);
        $manifest['version'] = str_repeat('1', 21);
        $manifest['about'] = str_repeat('a', 301);
        $manifest['header']['alt'] = str_repeat('a', 61);
        $manifest['footer']['note'] = str_repeat('n', 81);
        $manifest['sign_in']['eyebrow'] = str_repeat('e', 81);

        self::assertProblems($manifest, self::files(), [
            'name' => 'must be at most 40 characters',
            'version' => 'must be at most 20 characters',
            'about' => 'must be at most 300 characters',
            'header.alt' => 'must be at most 60 characters',
            'footer.note' => 'must be at most 80 characters',
            'sign_in.eyebrow' => 'must be at most 80 characters',
        ]);
    }

    /** @return iterable<string, array{string}> */
    public static function deceptiveText(): iterable
    {
        yield 'right-to-left override' => ["Programme\u{202E}lanigiro"];
        yield 'left-to-right embedding' => ["Pro\u{202A}gramme"];
        yield 'first-strong isolate' => ["Pro\u{2068}gramme\u{2069}"];
        yield 'zero-width space' => ["Pro\u{200B}gramme"];
        yield 'zero-width joiner' => ["Pro\u{200D}gramme"];
        yield 'word joiner' => ["Pro\u{2060}gramme"];
        yield 'byte order mark' => ["Pro\u{FEFF}gramme"];
        yield 'newline' => ["Pro\ngramme"];
        yield 'tab' => ["Pro\tgramme"];
        yield 'line separator' => ["Pro\u{2028}gramme"];
        // From the security review of #475: refused by category now.
        yield 'left-to-right mark' => ["Pro\u{200E}gramme"];
        yield 'right-to-left mark' => ["Pro\u{200F}gramme"];
        yield 'Arabic letter mark' => ["Pro\u{061C}gramme"];
        yield 'soft hyphen' => ["Pro\u{00AD}gramme"];
        yield 'invisible function application' => ["Pro\u{2061}gramme"];
        yield 'deprecated format character' => ["Pro\u{206A}gramme"];
        yield 'interlinear annotation' => ["Pro\u{FFF9}gramme"];
        yield 'tag character' => ["Programme\u{E0041}"];
        yield 'private use' => ["Pro\u{E000}gramme"];
        yield 'noncharacter' => ["Pro\u{FDD0}gramme"];
        yield 'unassigned' => ["Pro\u{0378}gramme"];
        yield 'C1 control' => ["Pro\u{0085}gramme"];
        yield 'Hangul filler' => ["Pro\u{3164}gramme"];
        yield 'halfwidth Hangul filler' => ["Pro\u{FFA0}gramme"];
        yield 'Mongolian vowel separator' => ["Pro\u{180E}gramme"];
        // From the re-check of #475: characters that render blank.
        yield 'braille blank' => ["Pro\u{2800}gramme"];
        yield 'combining grapheme joiner' => ["Pro\u{034F}gramme"];
        yield 'musical null notehead' => ["Pro\u{1D159}gramme"];
        yield 'musical begin beam' => ["Pro\u{1D173}gramme"];
        yield 'musical end phrase' => ["Pro\u{1D17A}gramme"];
    }

    #[DataProvider('deceptiveText')]
    public function testControlDirectionAndZeroWidthCharactersAreRefused(string $label): void
    {
        $manifest = self::manifest();
        $manifest['header']['link']['label'] = $label;

        self::assertProblems($manifest, self::files(), ['header.link.label' => 'must not contain control, direction, invisible or unassigned characters']);
    }

    public function testALabelOfOnlyAVariationSelectorIsRefused(): void
    {
        $manifest = self::manifest();
        $manifest['header']['link']['label'] = "\u{FE0F}";

        self::assertProblems($manifest, self::files(), ['header.link.label' => 'must contain at least one visible character']);
    }

    public function testEmptyTextAndNonTextAreRefused(): void
    {
        $manifest = self::manifest();
        $manifest['header']['alt'] = '   ';
        $manifest['footer']['lead'] = 42;

        self::assertProblems($manifest, self::files(), ['header.alt' => 'must not be empty', 'footer.lead' => 'must be text']);
    }

    // ---- refusals: links --------------------------------------------------------------------

    /** @return iterable<string, array{string}> */
    public static function badLinks(): iterable
    {
        yield 'http' => ['http://harbour.example/'];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'javascript in caps' => ['JAVASCRIPT:alert(1)'];
        yield 'data' => ['data:text/html,x'];
        yield 'scheme-relative' => ['//harbour.example/'];
        yield 'relative' => ['/programme/'];
        yield 'fragment only' => ['#programme'];
        yield 'credentials' => ['https://user:pass@harbour.example/'];
        yield 'user only' => ['https://user@harbour.example/'];
        yield 'space' => ['https://harbour.example/a b'];
        yield 'newline' => ["https://harbour.example/\n"];
        yield 'backslash' => ['https:\\\\harbour.example\\'];
        yield 'no host' => ['https:///programme'];
        yield 'too long' => ['https://harbour.example/' . str_repeat('a', 2048)];
        // From the security review of #475.
        yield 'international host not in punycode' => ["https://h\u{00E4}rbour.example/"];
        yield 'Cyrillic look-alike' => ["https://h\u{0430}rbour.example/"];
        yield 'C1 control' => ["https://harbour.example/\u{0085}"];
        yield 'direction mark' => ["https://harbour.example/\u{202E}"];
        yield 'two ports' => ['https://harbour.example:80:80/'];
        yield 'trailing newline' => ["https://harbour.example/\n"];
        // From the re-check of #475: the host must be a DNS name.
        yield 'percent-encoded NUL host' => ['https://%00/'];
        yield 'dot host' => ['https://./'];
        yield 'hyphen host' => ['https://-/'];
        yield 'port 0' => ['https://harbour.example:0/'];
        yield 'IPv4 literal' => ['https://192.0.2.1/'];
        yield 'IPv6 literal' => ['https://[2001:db8::1]/'];
        yield 'single label' => ['https://harbour/'];
        yield 'label ending in a hyphen' => ['https://harbour-.example/'];
    }

    public function testAPunycodeHostIsAccepted(): void
    {
        $manifest = self::manifest();
        $manifest['footer']['links'][0]['href'] = 'https://xn--hrbour-bua.example/impressum/';

        self::assertSame('https://xn--hrbour-bua.example/impressum/', ThemePackageValidator::validate(self::zip($manifest, self::files()))->footer?->links[0]->href);
    }

    public function testAnEntryNameIsHeldToTheStoredPathCap(): void
    {
        // The stored path's cap applies at upload, so it never fails in the database (#478 review).
        $fits = 'fonts/' . str_repeat('a', ThemePackageLimits::ENTRY_NAME_LENGTH - 12) . '.woff2';
        $long = 'fonts/' . str_repeat('a', ThemePackageLimits::ENTRY_NAME_LENGTH - 11) . '.woff2';
        self::assertSame(ThemePackageLimits::ENTRY_NAME_LENGTH, strlen($fits));
        $manifest = self::manifest();
        $files = self::files();
        unset($files['fonts/harbour-mono-400.woff2']);

        $manifest['fonts'][2]['files'][0]['file'] = $fits;
        self::assertSame($fits, ThemePackageValidator::validate(self::zip($manifest, $files + [$fits => self::woff2()]))->fonts[2]->files[0]->path);
        $manifest['fonts'][2]['files'][0]['file'] = $long;
        $messages = array_map(static fn ($problem): string => (string) $problem, self::problemsFor(self::zip($manifest, $files + [$long => self::woff2()]), true));
        self::assertNotEmpty(preg_grep('/^archive: fonts\/a+.*: must be at most 120 characters long, folder included\z/', $messages), implode("\n", $messages));
    }

    public function testAHostWithAPortIsAccepted(): void
    {
        $manifest = self::manifest();
        $manifest['footer']['links'][0]['href'] = 'https://harbour.example:8443/impressum/';

        self::assertSame('https://harbour.example:8443/impressum/', ThemePackageValidator::validate(self::zip($manifest, self::files()))->footer?->links[0]->href);
    }

    #[DataProvider('badLinks')]
    public function testOnlyAbsoluteHttpsLinksAreAccepted(string $href): void
    {
        $manifest = self::manifest();
        $manifest['footer']['links'][0]['href'] = $href;

        self::assertArrayHasKey('footer.links[0].href', self::problemsFor(self::zip($manifest, self::files())));
    }

    public function testLanguageTagsAndTheFooterLinkCountAreChecked(): void
    {
        $manifest = self::manifest();
        $manifest['footer']['links'][0]['lang'] = 'German';
        self::assertProblems($manifest, self::files(), ['footer.links[0].lang' => 'must be a language tag such as "de" or "en-GB"']);

        $manifest = self::manifest();
        $manifest['footer']['links'] = array_fill(0, 9, ['label' => 'Impressum', 'href' => 'https://harbour.example/impressum/']);
        self::assertProblems($manifest, self::files(), ['footer.links' => 'must be a list of at most 8 links']);
    }

    // ---- refusals: fonts --------------------------------------------------------------------

    public function testAFileThatIsNotWoff2IsRefused(): void
    {
        $files = self::files();
        $files['fonts/harbour-sans-600.woff2'] = "OTTO\x00\x01" . str_repeat("\x00", 60);

        self::assertProblems(self::manifest(), $files, ['fonts[0].files[0].file' => 'is not a WOFF2 font']);
    }

    /** @return iterable<string, array{string}> */
    public static function damagedWoff2(): iterable
    {
        $font = self::woff2();
        yield 'length is not the file size' => [substr_replace($font, pack('N', strlen($font) + 1), 8, 4)];
        yield 'no tables' => [substr_replace($font, pack('n', 0), 12, 2)];
        yield 'reserved field set' => [substr_replace($font, pack('n', 1), 14, 2)];
        yield 'base128 with a leading zero' => [substr_replace($font, "\x80", 49, 1)];
        yield 'compressed data past the end' => [substr_replace($font, pack('N', 999), 20, 4)];
        yield 'a font collection' => [substr_replace($font, 'ttcf', 4, 4)];
        yield 'shorter than the header' => [substr($font, 0, 40)];
    }

    #[DataProvider('damagedWoff2')]
    public function testADamagedWoff2HeaderOrDirectoryIsRefused(string $font): void
    {
        $files = self::files();
        $files['fonts/harbour-sans-600.woff2'] = $font;

        self::assertArrayHasKey('fonts[0].files[0].file', self::problemsFor(self::zip(self::manifest(), $files)));
    }

    public function testFontsMustCoverTheWeightsTheTypeRolesUse(): void
    {
        $manifest = self::manifest();
        $manifest['type']['display']['weight'] = 800;
        $manifest['type']['machine']['font'] = 'serif-text';

        self::assertProblems($manifest, self::files(), [
            'type.display.font' => 'has no file for weight 800',
            'type.machine.font' => 'must be the id of a font in fonts',
        ]);
    }

    public function testFontAndFileCountsAreCapped(): void
    {
        $manifest = self::manifest();
        $manifest['fonts'][] = $manifest['fonts'][2];
        self::assertProblems($manifest, self::files(), ['fonts' => 'must have at most 3 entries'], partial: true);

        $manifest = self::manifest();
        $files = self::files();
        for ($i = 0; $i < 4; ++$i) {
            $manifest['fonts'][1]['files'][] = ['file' => "fonts/harbour-text-{$i}.woff2", 'weight' => 100 * ($i + 1)];
            $files["fonts/harbour-text-{$i}.woff2"] = self::woff2();
        }
        self::assertProblems($manifest, $files, ['fonts' => 'may name at most 6 font files in all']);
    }

    public function testFontIdsAreUniqueAndLicencesAreUtf8(): void
    {
        $manifest = self::manifest();
        $manifest['fonts'][2]['id'] = 'body';
        $files = self::files();
        $files['fonts/ofl-harbour-sans.txt'] = "\xFF\xFE licence";

        self::assertProblems($manifest, $files, [
            'fonts[2].id' => 'is used by another font',
            'fonts[0].license' => 'must be a UTF-8 text file',
        ], partial: true);
    }

    // ---- refusals: the mark -----------------------------------------------------------------

    public function testTheMarkMustBeAPngOrWebp(): void
    {
        $image = imagecreatetruecolor(300, 100);
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();
        $files = self::files();
        $files['images/harbour-mark.png'] = $jpeg;

        self::assertProblems(self::manifest(), $files, ['header.mark' => 'must be a PNG or WebP image']);
    }

    /** @return iterable<string, array{int, int, string}> */
    public static function badMarkSizes(): iterable
    {
        yield 'too short' => [300, 95, 'must be at least 96 pixels tall'];
        yield 'too wide' => [1300, 300, 'must be at most 1200 × 400 pixels'];
        yield 'too tall' => [400, 401, 'must be at most 1200 × 400 pixels'];
        yield 'wider than 6:1' => [700, 100, 'must be at most 6 times as wide as it is tall'];
    }

    #[DataProvider('badMarkSizes')]
    public function testTheMarkSizeIsChecked(int $width, int $height, string $message): void
    {
        $files = self::files();
        $files['images/harbour-mark.png'] = self::mark($width, $height);

        self::assertProblems(self::manifest(), $files, ['header.mark' => $message]);
    }

    public function testAHugeDeclaredCanvasIsRefusedFromTheHeaderWithoutDecoding(): void
    {
        // A tiny PNG whose header claims 20000 × 20000: refused before GD would allocate it.
        $png = self::mark();
        $ihdr = pack('NN', 20000, 20000) . substr($png, 24, 5);
        $png = substr_replace($png, $ihdr . pack('N', crc32('IHDR' . $ihdr)), 16, 17);
        $files = self::files();
        $files['images/harbour-mark.png'] = $png;
        $before = memory_get_peak_usage();

        self::assertProblems(self::manifest(), $files, ['header.mark' => 'must be at most 1200 × 400 pixels']);
        self::assertLessThan(64 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    public function testAPngWhoseFirstChunkIsNotIhdrIsRefused(): void
    {
        $png = self::mark();
        $text = "Comment\x00x";
        $chunk = pack('N', strlen($text)) . 'tEXt' . $text . pack('N', crc32('tEXt' . $text));
        $files = self::files();
        $files['images/harbour-mark.png'] = substr_replace($png, $chunk, 8, 0);

        self::assertProblems(self::manifest(), $files, ['header.mark' => 'could not be read']);
    }

    public function testAnAnimatedPngIsRefused(): void
    {
        $png = self::mark();
        $actl = pack('NN', 2, 0);
        $chunk = pack('N', 8) . 'acTL' . $actl . pack('N', crc32('acTL' . $actl));
        $files = self::files();
        $files['images/harbour-mark.png'] = substr_replace($png, $chunk, 33, 0);

        self::assertProblems(self::manifest(), $files, ['header.mark' => 'must not be animated']);
    }

    public function testAnAnimatedWebpIsRefused(): void
    {
        // RIFF/WEBP with a VP8X chunk whose animation flag is set, then an ANIM chunk.
        $vp8x = "\x02\x00\x00\x00" . "\x2B\x01\x00" . "\x63\x00\x00";
        $anim = str_repeat("\x00", 6);
        $body = 'WEBP' . 'VP8X' . pack('V', 10) . $vp8x . 'ANIM' . pack('V', 6) . $anim;
        $webp = 'RIFF' . pack('V', strlen($body)) . $body;
        $manifest = self::manifest();
        $manifest['header']['mark'] = 'images/harbour-mark.webp';
        $files = self::files();
        unset($files['images/harbour-mark.png']);
        $files['images/harbour-mark.webp'] = $webp;

        self::assertProblems($manifest, $files, ['header.mark' => 'must not be animated']);
    }

    public function testAWebpMarkIsAcceptedAndReencodedAsPng(): void
    {
        $image = imagecreatetruecolor(240, 96);
        ob_start();
        imagewebp($image);
        $webp = (string) ob_get_clean();
        $manifest = self::manifest();
        $manifest['header']['mark'] = 'images/harbour-mark.webp';
        $files = self::files();
        unset($files['images/harbour-mark.png']);
        $files['images/harbour-mark.webp'] = $webp;

        $package = ThemePackageValidator::validate(self::zip($manifest, $files));

        self::assertStringStartsWith("\x89PNG", (string) $package->markPng);
    }

    // ---- refusals: contrast -----------------------------------------------------------------

    public function testAFailingPairNamesBothRolesTheRatioAndTheTarget(): void
    {
        $manifest = self::manifest();
        $manifest['colors']['dark']['text-muted'] = '#5f6672';
        $manifest['colors']['dark']['accent-stripe'] = '#1a1d22';

        $problems = self::problemsFor(self::zip($manifest, self::files()), all: true);
        $messages = array_map(static fn (ThemeProblem $problem) => (string) $problem, $problems);

        self::assertContains('colors.dark: text-muted on raised = 2.82, needs 4.5', $messages);
        self::assertContains('colors.dark: accent-stripe on surface = 1.06, needs 3', $messages);
    }

    public function testThereAreNoExceptionsForThemes(): void
    {
        // The built-in light schemes' accepted honey halo is not an exception for a theme.
        $manifest = self::manifest();
        $manifest['colors']['dark']['live'] = '#1f2a24';

        $messages = array_map('strval', self::problemsFor(self::zip($manifest, self::files()), all: true));

        self::assertContains('colors.dark: live on ground = 1.31, needs 3', $messages);
    }

    public function testTheContrastFormulaMatchesTheWcagReferenceValues(): void
    {
        self::assertSame('21.0', number_format(ThemeContrast::ratio('#000000', '#ffffff'), 1));
        self::assertSame('4.48', number_format(ThemeContrast::ratio('#777777', '#ffffff'), 2));
        self::assertSame('6.1', number_format(ThemeContrast::ratio('#14111c', '#f06a3b'), 1));
    }

    public function testEveryProblemIsReportedAtOnce(): void
    {
        $manifest = self::manifest();
        $manifest['name'] = '';
        $manifest['switches']['panel_shadows'] = 'off';
        $manifest['footer']['parent']['href'] = 'http://harbour.example/';
        $manifest['colors']['dark']['text-muted'] = '#5f6672';

        $problems = self::problemsFor(self::zip($manifest, self::files() + ['images/spare.png' => self::mark()]), all: true);
        $keys = array_map(static fn (ThemeProblem $problem) => $problem->key, $problems);

        foreach (['name', 'switches.panel_shadows', 'footer.parent.href', 'colors.dark', 'archive: images/spare.png'] as $key) {
            self::assertContains($key, $keys);
        }
    }

    // ---- helpers ----------------------------------------------------------------------------

    /** @return array<string, mixed> The spec's Harbour manifest. */
    private static function manifest(): array
    {
        return [
            'format' => 1,
            'name' => 'Harbour',
            'version' => '2026.12.1',
            'about' => "Harbour Collective's look, from harbour.example's stylesheet at 4f2c9e1.",
            'modes' => ['dark'],
            'colors' => ['dark' => self::HARBOUR_DARK],
            'type' => [
                'body' => ['font' => 'body', 'weight' => 300],
                'display' => ['font' => 'display', 'weight' => 700, 'case' => 'uppercase', 'tracking' => 0.04],
                'control' => ['font' => 'display', 'weight' => 600, 'case' => 'uppercase', 'tracking' => 0.06],
                'machine' => ['font' => 'mono', 'tracking' => 0.04],
            ],
            'fonts' => [
                ['id' => 'display', 'family' => 'Harbour Sans', 'fallback' => 'sans-serif',
                    'files' => [['file' => 'fonts/harbour-sans-600.woff2', 'weight' => 600], ['file' => 'fonts/harbour-sans-700.woff2', 'weight' => 700]],
                    'license' => 'fonts/ofl-harbour-sans.txt'],
                ['id' => 'body', 'family' => 'Harbour Text', 'fallback' => 'sans-serif',
                    'files' => [['file' => 'fonts/harbour-text-variable.woff2', 'weight' => [100, 900]]],
                    'license' => 'fonts/ofl-harbour-text.txt'],
                ['id' => 'mono', 'family' => 'Harbour Mono', 'fallback' => 'monospace',
                    'files' => [['file' => 'fonts/harbour-mono-400.woff2', 'weight' => 400]],
                    'license' => 'licenses/ofl-harbour-mono.txt'],
            ],
            'shape' => ['radius-1' => 0, 'radius-2' => 0, 'radius-field' => 0, 'radius-bubble' => 0.125, 'radius-sheet' => 0, 'radius-pill' => 'pill'],
            'switches' => ['presence_style' => 'lamp', 'warm_glow' => false, 'sign_in_illustration' => false, 'panel_shadows' => false],
            'header' => [
                'mark' => 'images/harbour-mark.png', 'alt' => 'Harbour Collective', 'href' => 'https://harbour.example/',
                'link' => ['label' => 'Programme', 'href' => 'https://harbour.example/programme/'],
            ],
            'footer' => [
                'lead' => 'Part of', 'parent' => ['label' => 'Harbour Collective', 'href' => 'https://harbour.example/'],
                'note' => 'Pier 2 · Blue quay',
                'links' => [
                    ['label' => 'Impressum', 'href' => 'https://harbour.example/impressum/', 'lang' => 'de'],
                    ['label' => 'Datenschutz', 'href' => 'https://harbour.example/datenschutz/#chat', 'lang' => 'de'],
                ],
            ],
            'sign_in' => ['eyebrow' => 'Pier 2 · Blue quay · Chat'],
        ];
    }

    /** @return array<string, string> The files the Harbour manifest names. */
    private static function files(): array
    {
        return [
            'fonts/harbour-sans-600.woff2' => self::woff2(),
            'fonts/harbour-sans-700.woff2' => self::woff2(),
            'fonts/harbour-text-variable.woff2' => self::woff2(),
            'fonts/harbour-mono-400.woff2' => self::woff2(),
            'fonts/ofl-harbour-sans.txt' => "Fictional licence for the Harbour test fonts.\n",
            'fonts/ofl-harbour-text.txt' => "Fictional licence for the Harbour test fonts.\n",
            'licenses/ofl-harbour-mono.txt' => "Fictional licence for the Harbour test fonts.\n",
            'images/harbour-mark.png' => self::mark(),
        ];
    }

    /** The smallest well-formed WOFF2: the header, one untransformed table, four bytes of data. */
    private static function woff2(): string
    {
        $directory = "\x01" . "\x36"; // 'head' (known tag 1), transform 0; origLength 54
        $data = "\x00\x00\x00\x00";
        $length = 48 + strlen($directory) + strlen($data);

        return 'wOF2' . "\x00\x01\x00\x00" . pack('NnnNNnnNNNNN', $length, 1, 0, 54, strlen($data), 1, 0, 0, 0, 0, 0, 0)
            . $directory . $data;
    }

    private static function mark(int $width = 300, int $height = 100): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 0x2f, 0x81, 0xf7));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /**
     * @param array<string, mixed>|null $manifest null for no generated theme.json
     * @param array<string, string> $files
     */
    private static function zip(?array $manifest, array $files, ?callable $adjust = null): string
    {
        $path = TestScratch::path('theme-package') . '.zip';
        $archive = new ZipArchive();
        $archive->open($path, ZipArchive::CREATE | ZipArchive::EXCL);
        if ($manifest !== null) {
            $archive->addFromString('theme.json', (string) json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        }
        foreach ($files as $name => $bytes) {
            $archive->addFromString($name, $bytes);
        }
        if ($adjust !== null) {
            $adjust($archive);
        }
        $archive->close();
        $zip = (string) file_get_contents($path);
        TestScratch::remove($path);

        return $zip;
    }

    /** Rewrites an entry's uncompressed size in its local header and its central directory record. */
    private static function patchDeclaredSize(string $zip, string $name, int $actual, int $claimed): string
    {
        foreach (["PK\x03\x04" => 22, "PK\x01\x02" => 24] as $signature => $sizeOffset) {
            $at = 0;
            while (($at = strpos($zip, $signature, $at)) !== false) {
                $nameOffset = $signature === "PK\x03\x04" ? 30 : 46;
                $nameLength = unpack('v', $zip, $at + ($signature === "PK\x03\x04" ? 26 : 28))[1];
                if (substr($zip, $at + $nameOffset, $nameLength) === $name && unpack('V', $zip, $at + $sizeOffset)[1] === $actual) {
                    $zip = substr_replace($zip, pack('V', $claimed), $at + $sizeOffset, 4);
                }
                $at += 4;
            }
        }

        return $zip;
    }

    /** @return array<string, ThemeProblem>|list<ThemeProblem> by key, or every problem as a list */
    private static function problemsFor(string $zip, bool $all = false): array
    {
        try {
            ThemePackageValidator::validate($zip);
        } catch (ThemePackageRefused $refused) {
            if ($all) {
                return $refused->problems;
            }
            $byKey = [];
            foreach ($refused->problems as $problem) {
                $byKey[$problem->key] ??= $problem;
            }

            return $byKey;
        }
        self::fail('The package was accepted.');
    }

    /**
     * @param array<string, mixed> $manifest
     * @param array<string, string> $files
     * @param array<string, ?string> $expected key => message (null: any message)
     */
    private static function assertProblems(array $manifest, array $files, array $expected, bool $partial = false): void
    {
        self::assertRefusedBytes(self::zip($manifest, $files), $expected, $partial);
    }

    /** @param array<string, ?string> $expected */
    private static function assertRefusedBytes(string $zip, array $expected, bool $partial = false): void
    {
        $problems = self::problemsFor($zip);
        $shown = implode("\n", array_map('strval', array_values($problems)));
        foreach ($expected as $key => $message) {
            self::assertArrayHasKey($key, $problems, $shown);
            if ($message !== null) {
                self::assertSame($message, $problems[$key]->message, $shown);
            }
        }
        if (!$partial) {
            $want = array_keys($expected);
            $got = array_keys($problems);
            sort($want);
            sort($got);
            self::assertSame($want, $got, $shown);
        }
    }
}
