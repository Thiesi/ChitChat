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
 * A short public description of the installation, shown to signed-out
 * visitors on the sign-in page (#429): who runs it and what it is for. It is
 * an optional Super-Administrator setting; empty, the default, shows nothing.
 *
 * Plain text only, never Markdown or links. The stored text is what the
 * administrator typed, with line endings normalised to "\n" and trimmed.
 * Blank lines separate paragraphs; a single line break inside a paragraph is
 * kept as a line break. Its language (`de` or `en`) marks it for screen readers.
 */
final class SignInDescriptionService
{
    public const MAXIMUM_LENGTH = 1000;

    /** The languages the description may be written in, as for hosted documents. */
    public const LANGUAGES = ['de', 'en'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * The description for rendering the sign-in page, or null. The page must
     * still render when the database is unavailable, so a failure means none.
     *
     * @return ?array{text:string, lang:string}
     */
    public static function resolve(Config $config): ?array
    {
        try {
            return (new self(Database::connect($config)))->current();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Normalises what the administrator typed: "\r\n" and "\r" become "\n",
     * surrounding whitespace goes, and an empty result means none. Rejects
     * invalid UTF-8, control characters other than line breaks and tabs, and
     * more than 1000 characters.
     */
    public static function normalize(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new ApiException(400, 'validation_error', 'sign_in_description must be valid UTF-8.');
        }
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text), " \t\n");
        if ($text === '') {
            return null;
        }
        if (preg_match('/[^\P{Cc}\n\t]|[\p{Cf}\p{Zl}\p{Zp}]/u', $text) === 1) {
            throw new ApiException(400, 'validation_error', 'sign_in_description must not contain control characters.');
        }
        if (mb_strlen($text) > self::MAXIMUM_LENGTH) {
            throw new ApiException(400, 'validation_error',
                sprintf('sign_in_description must contain at most %d characters.', self::MAXIMUM_LENGTH));
        }

        return $text;
    }

    public static function language(mixed $lang): string
    {
        if (!is_string($lang) || !in_array($lang, self::LANGUAGES, true)) {
            throw new ApiException(400, 'validation_error', 'sign_in_description_lang must be one of: ' . implode(', ', self::LANGUAGES) . '.');
        }

        return $lang;
    }

    /**
     * The paragraphs, each a list of its lines: blank lines separate
     * paragraphs, and a single line break stays inside one.
     *
     * @return list<list<string>>
     */
    public static function paragraphs(string $text): array
    {
        $paragraphs = [];
        foreach (preg_split('/\n[ \t]*\n\s*/', $text) ?: [] as $paragraph) {
            $lines = array_values(array_filter(array_map(static fn (string $line): string => trim($line, " \t"),
                explode("\n", $paragraph)), static fn (string $line): bool => $line !== ''));
            if ($lines !== []) {
                $paragraphs[] = $lines;
            }
        }

        return $paragraphs;
    }

    /**
     * The public form for session.php: both keys null without a description.
     *
     * @param ?array{text:string, lang:string} $description
     * @return array{sign_in_description:?string, sign_in_description_lang:?string}
     */
    public static function toPublic(?array $description): array
    {
        return [
            'sign_in_description' => $description['text'] ?? null,
            'sign_in_description_lang' => $description === null ? null : $description['lang'],
        ];
    }

    /** @return array{text:?string, lang:string, maximum_length:int} */
    public function get(AuthenticatedUser $actor): array
    {
        self::requireSuperAdministrator($actor);
        $row = $this->row();

        return self::describe($row['text'], $row['lang']);
    }

    /** @return array{text:?string, lang:string, maximum_length:int} */
    public function update(AuthenticatedUser $actor, ?string $text, string $lang, string $ipAddress): array
    {
        self::requireSuperAdministrator($actor);
        $text = self::normalize($text);
        $lang = self::language($lang);

        $this->pdo->beginTransaction();
        try {
            $old = $this->row('FOR UPDATE');
            if ($old['text'] !== $text || $old['lang'] !== $lang) {
                $statement = $this->pdo->prepare('UPDATE system_settings SET sign_in_description = :text, sign_in_description_lang = :lang, updated_at = NOW() WHERE id = 1');
                if ($statement === false) {
                    throw new RuntimeException('Unable to prepare sign-in description update.');
                }
                $statement->bindValue(':text', $text, $text === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
                $statement->bindValue(':lang', $lang);
                $statement->execute();
                // The text itself is public and may be long; the audit records that it changed, not what it says.
                (new AuditLogger($this->pdo))->log(
                    actorUserId: $actor->id,
                    action: 'system.sign_in_description_updated',
                    subjectType: 'system_settings',
                    subjectId: '1',
                    metadata: [
                        'old_length' => $old['text'] === null ? 0 : mb_strlen($old['text']),
                        'new_length' => $text === null ? 0 : mb_strlen($text),
                        'old_lang' => $old['lang'],
                        'new_lang' => $lang,
                    ],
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

        return self::describe($text, $lang);
    }

    /** @return ?array{text:string, lang:string} */
    public function current(): ?array
    {
        $row = $this->row();

        return $row['text'] === null ? null : ['text' => $row['text'], 'lang' => $row['lang']];
    }

    /** @return array{text:?string, lang:string} */
    private function row(string $lock = ''): array
    {
        $statement = $this->pdo->query('SELECT sign_in_description, sign_in_description_lang FROM system_settings WHERE id = 1 ' . $lock);
        $row = $statement === false ? false : $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new RuntimeException('System settings are missing.');
        }

        return [
            'text' => is_string($row['sign_in_description']) ? $row['sign_in_description'] : null,
            'lang' => (string) $row['sign_in_description_lang'],
        ];
    }

    /** @return array{text:?string, lang:string, maximum_length:int} */
    private static function describe(?string $text, string $lang): array
    {
        return ['text' => $text, 'lang' => $lang, 'maximum_length' => self::MAXIMUM_LENGTH];
    }

    private static function requireSuperAdministrator(AuthenticatedUser $actor): void
    {
        if (!$actor->hasRole('super_admin')) {
            throw new ApiException(403, 'forbidden', 'The sign-in description requires Super-Administrator access.');
        }
    }
}
