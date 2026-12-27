<?php

declare(strict_types=1);

use ChitChat\Theme\Package\ThemePackageValidator;
use PHPUnit\Framework\TestCase;

/**
 * #462 PR 3: ThemePackageValidatorTest skips without zip, intl and GD with WebP. CI loads them,
 * so there a missing extension fails here instead of silently skipping every validator test.
 */
final class ThemePackageAvailabilityTest extends TestCase
{
    public function testTheValidatorIsAvailableInCi(): void
    {
        if (getenv('GITHUB_ACTIONS') !== 'true') {
            self::markTestSkipped('Only enforced in CI; locally, load zip, intl and gd to run the validator tests.');
        }
        self::assertTrue(ThemePackageValidator::available(), 'CI must load zip, intl and GD with WebP (ci.yml).');
    }

    /**
     * spomky-labs/pki-framework brings symfony/polyfill-intl-normalizer, which defines a
     * Normalizer class where intl is missing. Upload still needs the extension, as the admin
     * card and the documentation say. Runs only on a PHP with zip and GD (with WebP) but without
     * intl, where nothing else keeps upload unavailable; CI loads intl, so not there.
     */
    public function testAPolyfilledNormalizerDoesNotStandInForIntl(): void
    {
        if (extension_loaded('intl')) {
            self::markTestSkipped('intl is loaded here; this checks a PHP without it.');
        }
        if (!class_exists(\ZipArchive::class) || !function_exists('imagecreatefromstring') || !function_exists('imagepng')
            || !function_exists('imagecreatefromwebp')) {
            self::markTestSkipped('Needs zip and GD with WebP, so that only intl is missing.');
        }
        self::assertTrue(class_exists(\Normalizer::class), 'The polyfill defines the class.');
        self::assertFalse((new ReflectionClass(\Normalizer::class))->isInternal());
        self::assertFalse(ThemePackageValidator::available());
    }
}
