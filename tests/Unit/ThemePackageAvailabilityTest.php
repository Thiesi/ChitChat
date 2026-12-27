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
     * card and the documentation say. Runs only where intl is not loaded, so not in CI.
     */
    public function testAPolyfilledNormalizerDoesNotStandInForIntl(): void
    {
        if (extension_loaded('intl')) {
            self::markTestSkipped('intl is loaded here; this checks a PHP without it.');
        }
        self::assertFalse(ThemePackageValidator::available());
    }
}
