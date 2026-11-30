<?php

declare(strict_types=1);
namespace ChitChat\Admin;

use ChitChat\Audit\AuditLogger;
use ChitChat\Auth\AuthenticatedUser;
use ChitChat\Config;
use ChitChat\Database;
use ChitChat\Http\ApiException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * The name the installation presents to people: page titles and headings,
 * passkey prompts, push notifications, exports and status output. It is an
 * optional Super-Administrator override; without one, APP_NAME applies.
 *
 * With it goes whether the signed-out pages' lockup says "on ChitChat" under a
 * renamed installation's name (#429): shown by default, hidden on request.
 */
final class ApplicationNameService
{
    public const MAXIMUM_LENGTH = 64;

    private readonly AuditLogger $audit;

    public function __construct(private readonly PDO $pdo, private readonly Config $config)
    {
        $this->audit = new AuditLogger($pdo);
    }

    /**
     * The effective name for rendering a page. Pages must still render when the
     * database is unavailable, so a lookup failure falls back to APP_NAME.
     */
    public static function resolve(Config $config): string
    {
        try {
            return (new self(Database::connect($config), $config))->effective();
        } catch (Throwable) {
            return $config->applicationName;
        }
    }

    /** Trims the name and rejects empty, overlong, or control-character names. */
    public static function normalize(string $name): string
    {
        $trimmed = trim($name);
        if ($trimmed === '' || mb_strlen($trimmed) > self::MAXIMUM_LENGTH) {
            throw new ApiException(
                400,
                'validation_error',
                sprintf('application_name must contain 1 to %d characters.', self::MAXIMUM_LENGTH),
            );
        }
        if (preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $trimmed) !== 0) {
            throw new ApiException(400, 'validation_error', 'application_name must not contain control characters.');
        }
        return $trimmed;
    }

    /**
     * Whether the lockup may say "on ChitChat" (#429). Pages must still render
     * when the database is unavailable, so a lookup failure keeps the line.
     */
    public static function showsPlatformLine(Config $config): bool
    {
        try {
            return (new self(Database::connect($config), $config))->platformLine();
        } catch (Throwable) {
            return true;
        }
    }

    public function effective(): string
    {
        return $this->override() ?? $this->config->applicationName;
    }

    /** @return array{override: string|null, default: string, effective: string, show_platform_line: bool} */
    public function get(AuthenticatedUser $actor): array
    {
        $this->requireSuperAdministrator($actor);
        return $this->describe();
    }

    /**
     * @param string|null $name null restores the APP_NAME server default
     * @param bool|null $showPlatformLine null leaves the "on ChitChat" choice unchanged (#429)
     * @return array{override: string|null, default: string, effective: string, show_platform_line: bool, icon_notice:?string}
     */
    public function update(AuthenticatedUser $actor, ?string $name, string $ipAddress, ?bool $showPlatformLine = null): array
    {
        $this->requireSuperAdministrator($actor);
        $name = $name === null ? null : self::normalize($name);

        $this->pdo->beginTransaction();
        try {
            $lock = $this->pdo->query('SELECT id FROM system_settings WHERE id = 1 FOR UPDATE');
            if ($lock === false || $lock->fetchColumn() === false) {
                throw new RuntimeException('Unable to lock system settings.');
            }
            $old = $this->override();
            $statement = $this->pdo->prepare('UPDATE system_settings SET application_name = :name WHERE id = 1');
            if ($statement === false) {
                throw new RuntimeException('Unable to prepare application-name update.');
            }
            $statement->bindValue(':name', $name, $name === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $statement->execute();
            $iconNotice = (new \ChitChat\InstallationIcon\IconService($this->pdo, $this->config))->renameInitial(
                $actor, $name ?? $this->config->applicationName, $ipAddress);
            $this->audit->log(
                actorUserId: $actor->id,
                action: 'system.application_name_updated',
                subjectType: 'system_settings',
                subjectId: '1',
                metadata: ['old' => $old, 'new' => $name],
                ipAddress: $ipAddress,
            );
            $oldLine = $this->platformLine();
            if ($showPlatformLine !== null && $showPlatformLine !== $oldLine) {
                $line = $this->pdo->prepare('UPDATE system_settings SET show_platform_line = :show WHERE id = 1');
                if ($line === false) {
                    throw new RuntimeException('Unable to prepare platform-line update.');
                }
                $line->bindValue(':show', $showPlatformLine, PDO::PARAM_BOOL);
                $line->execute();
                $this->audit->log(
                    actorUserId: $actor->id,
                    action: 'system.platform_line_updated',
                    subjectType: 'system_settings',
                    subjectId: '1',
                    metadata: ['old' => $oldLine, 'new' => $showPlatformLine],
                    ipAddress: $ipAddress,
                );
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        return $this->describe() + ['icon_notice' => $iconNotice];
    }

    /** @return array{override: string|null, default: string, effective: string, show_platform_line: bool} */
    private function describe(): array
    {
        $override = $this->override();
        return [
            'override' => $override,
            'default' => $this->config->applicationName,
            'effective' => $override ?? $this->config->applicationName,
            'show_platform_line' => $this->platformLine(),
        ];
    }

    private function platformLine(): bool
    {
        $statement = $this->pdo->query('SELECT show_platform_line FROM system_settings WHERE id = 1');
        if ($statement === false) {
            throw new RuntimeException('Unable to query the platform line setting.');
        }
        $value = $statement->fetchColumn();
        if ($value === false) {
            throw new RuntimeException('System settings are missing.');
        }
        return in_array($value, [true, 1, '1', 't', 'true'], true);
    }

    private function override(): ?string
    {
        $statement = $this->pdo->query('SELECT application_name FROM system_settings WHERE id = 1');
        if ($statement === false) {
            throw new RuntimeException('Unable to query the application name.');
        }
        $value = $statement->fetchColumn();
        return is_string($value) ? $value : null;
    }

    private function requireSuperAdministrator(AuthenticatedUser $actor): void
    {
        if (!$actor->hasRole('super_admin')) {
            throw new ApiException(403, 'forbidden', 'The application name requires Super-Administrator access.');
        }
    }
}
