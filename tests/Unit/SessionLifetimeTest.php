<?php

declare(strict_types=1);

namespace ChitChat\Tests\Unit;

use ChitChat\Auth\SessionManager;
use ChitChat\Config;
use ChitChat\Tests\Support\TestScratch;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** SessionManager::start() owns session.gc_maxlifetime instead of inheriting php.ini's 1440 s (#488). */
final class SessionLifetimeTest extends TestCase
{
    private ?string $directory = null;

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $_SESSION = [];
        putenv('SESSION_IDLE_DAYS');
        if ($this->directory !== null) {
            TestScratch::remove($this->directory);
        }
    }

    #[RunInSeparateProcess]
    public function testStartReplacesPhpsDefaultWithThirtyDays(): void
    {
        self::assertSame(2_592_000, $this->effectiveLifetimeAfterStart(null));
    }

    #[RunInSeparateProcess]
    public function testStartUsesTheConfiguredNumberOfDays(): void
    {
        self::assertSame(7 * 86_400, $this->effectiveLifetimeAfterStart('7'));
    }

    #[RunInSeparateProcess]
    public function testTheBoundsMapToOneDayAndOneYear(): void
    {
        self::assertSame(86_400, $this->effectiveLifetimeAfterStart('1'));
        session_destroy();
        self::assertSame(365 * 86_400, $this->effectiveLifetimeAfterStart('365'));
    }

    public function testAHostPinnedLifetimeIsReportedWithOnlyTheTwoValues(): void
    {
        self::assertNull(SessionManager::lifetimeMismatch('2592000', '2592000'));
        $pinned = SessionManager::lifetimeMismatch('2592000', '1440');
        self::assertIsString($pinned);
        self::assertStringContainsString('session.gc_maxlifetime is 1440, not the 2592000 seconds SESSION_IDLE_DAYS', $pinned);
        self::assertStringContainsString('php_admin_value', $pinned);
        self::assertStringContainsString('is unavailable', (string) SessionManager::lifetimeMismatch('2592000', false));
    }

    private function effectiveLifetimeAfterStart(?string $days): int
    {
        putenv($days === null ? 'SESSION_IDLE_DAYS' : 'SESSION_IDLE_DAYS=' . $days);
        $config = Config::fromEnvironment();
        // What an unconfigured php.ini gives: the accidental 24-minute idle timeout.
        ini_set('session.gc_maxlifetime', '1440');
        // gc_probability 0: this test must never collect anything.
        ini_set('session.gc_probability', '0');
        ini_set('session.cache_limiter', '');
        $this->directory ??= TestScratch::directory('session-lifetime');
        session_save_path($this->directory);

        SessionManager::start($config);

        self::assertSame(PHP_SESSION_ACTIVE, session_status());
        $value = ini_get('session.gc_maxlifetime');
        self::assertIsString($value);
        self::assertMatchesRegularExpression('/\A[0-9]+\z/', $value);
        return (int) $value;
    }
}
