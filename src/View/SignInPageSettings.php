<?php

declare(strict_types=1);
namespace ChitChat\View;

use ChitChat\Admin\SignInDescriptionService;
use ChitChat\Config;
use ChitChat\Database;
use PDO;
use Throwable;

/**
 * What the signed-out pages show from the installation's settings (#429):
 * the effective name, whether the lockup says "on ChitChat", and the sign-in
 * description. Read with one query and kept for the rest of the request, so
 * the lockup and the description cost no extra database connection.
 *
 * Pages must still render when the database is unavailable: a failed read
 * means APP_NAME, the line shown, and no description.
 */
final class SignInPageSettings
{
    /** @var ?array{name:string, platform_line:bool, description:?array{text:string, lang:string}} */
    private static ?array $cache = null;

    /** @return array{name:string, platform_line:bool, description:?array{text:string, lang:string}} */
    public static function read(Config $config): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $defaults = ['name' => $config->applicationName, 'platform_line' => true, 'description' => null];
        try {
            $statement = Database::connect($config)->query(
                'SELECT application_name, show_platform_line, sign_in_description, sign_in_description_lang FROM system_settings WHERE id = 1');
            $row = $statement === false ? false : $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return self::$cache = $defaults;
            }
            $text = is_string($row['sign_in_description']) ? $row['sign_in_description'] : null;
            $lang = (string) $row['sign_in_description_lang'];

            return self::$cache = [
                'name' => is_string($row['application_name']) ? $row['application_name'] : $config->applicationName,
                'platform_line' => in_array($row['show_platform_line'], [true, 1, '1', 't', 'true'], true),
                'description' => $text === null ? null
                    : ['text' => $text, 'lang' => in_array($lang, SignInDescriptionService::LANGUAGES, true) ? $lang : 'en'],
            ];
        } catch (Throwable) {
            return self::$cache = $defaults;
        }
    }

    /** Called after a change in this process, so the next read sees it (and by tests). */
    public static function forget(): void
    {
        self::$cache = null;
    }
}
