<?php

declare(strict_types=1);
namespace ChitChat\Theme\Package;

/**
 * The link rules for a theme package (#462, spec section 3): an absolute https address with a
 * host, no credentials, no whitespace, controls or backslashes, at most 2048 characters. That
 * also rules out fragment-only and relative links and every other scheme (javascript:, data:).
 * View\ThemeChrome checks again when it renders.
 */
final class ThemeUrl
{
    /** BCP 47, simplified as in the spec. */
    private const LANG = '/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})*$/';

    /** A problem message, or null when the address is acceptable. */
    public static function problem(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return 'must be an https address';
        }
        if (strlen($value) > ThemePackageLimits::URL_LENGTH) {
            return 'must be at most ' . ThemePackageLimits::URL_LENGTH . ' characters';
        }
        if (preg_match('/[\s\x00-\x1F\x7F\\\\]/', $value) === 1 || !mb_check_encoding($value, 'UTF-8')) {
            return 'must not contain spaces, control characters or backslashes';
        }
        $parts = parse_url($value);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '') {
            return 'must be an absolute https address';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'must not contain a user name or password';
        }

        return null;
    }

    public static function langProblem(mixed $value): ?string
    {
        return is_string($value) && preg_match(self::LANG, $value) === 1 ? null : 'must be a language tag such as "de" or "en-GB"';
    }
}
