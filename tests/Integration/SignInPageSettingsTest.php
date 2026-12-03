<?php

declare(strict_types=1);

namespace ChitChat\Tests\Integration;

use ChitChat\Admin\ApplicationNameService;
use ChitChat\Admin\SignInDescriptionService;
use ChitChat\Auth\AuthService;
use ChitChat\View\SignInPageSettings;

/**
 * #429: the signed-out pages read the name, the lockup's line and the description
 * once per request. Every later read in the same request comes from that one read,
 * so the lockup and the description add no database connection.
 */
final class SignInPageSettingsTest extends DatabaseTestCase
{
    protected function tearDown(): void
    {
        SignInPageSettings::forget();
        parent::tearDown();
    }

    public function testOneReadServesTheWholeRequestUntilAChangeForgetsIt(): void
    {
        SignInPageSettings::forget();
        self::assertSame(['name' => $this->config->applicationName, 'platform_line' => true, 'description' => null],
            SignInPageSettings::read($this->config));

        // A change behind its back is not seen: later reads in the request reuse the first one.
        $this->pdo->exec("UPDATE system_settings SET application_name = 'Behind', show_platform_line = FALSE, sign_in_description = 'Hidden', sign_in_description_lang = 'de' WHERE id = 1");
        self::assertSame($this->config->applicationName, SignInPageSettings::read($this->config)['name']);
        self::assertTrue(SignInPageSettings::read($this->config)['platform_line']);

        SignInPageSettings::forget();
        self::assertSame(['name' => 'Behind', 'platform_line' => false, 'description' => ['text' => 'Hidden', 'lang' => 'de']],
            SignInPageSettings::read($this->config));

        // Saving through the services forgets the read, so the same process sees its own change.
        $root = (new AuthService($this->pdo, $this->config))->register('Root', 'a very secure password', '127.0.0.1');
        (new SignInDescriptionService($this->pdo))->update($root, "Neu\r\n\r\nZwei", 'de', '127.0.0.1');
        self::assertSame(['text' => "Neu\n\nZwei", 'lang' => 'de'], SignInPageSettings::read($this->config)['description']);
        (new ApplicationNameService($this->pdo, $this->config))->update($root, 'Harbor Chat', '127.0.0.1', true);
        self::assertSame('Harbor Chat', SignInPageSettings::read($this->config)['name']);
        self::assertTrue(SignInPageSettings::read($this->config)['platform_line']);
    }
}
