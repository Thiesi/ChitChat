<?php

declare(strict_types=1);
namespace ChitChat\Theme\Package;

/**
 * The link rules for a theme package (#462, spec section 3): an absolute https address with a
 * host, at most 2048 characters, written in printable ASCII only. An international host must
 * be punycode, which also keeps out direction marks, C1 controls such as U+0085 and look-alike
 * letters. No backslash, no credentials, and no ':' in the host (`https://a.example:80:80/`
 * parses to the host `a.example:80`). That also rules out fragment-only and relative links and
 * every other scheme (javascript:, data:). View\ThemeChrome checks again when it renders.
 */
final class ThemeUrl
{
    /** BCP 47, simplified as in the spec. \z, not $: $ also matches before a trailing newline. */
    private const LANG = '/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})*\z/';
    /** Printable ASCII, no space. */
    private const PRINTABLE = '/^[\x21-\x7E]+\z/';

    /** A problem message, or null when the address is acceptable. */
    public static function problem(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return 'must be an https address';
        }
        if (strlen($value) > ThemePackageLimits::URL_LENGTH) {
            return 'must be at most ' . ThemePackageLimits::URL_LENGTH . ' characters';
        }
        if (preg_match(self::PRINTABLE, $value) !== 1 || str_contains($value, '\\')) {
            return 'must be printable ASCII without spaces or backslashes (write an international domain in punycode)';
        }
        $parts = parse_url($value);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '') {
            return 'must be an absolute https address';
        }
        if (str_contains($parts['host'], ':')) {
            return 'must have a host name without a colon';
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
