<?php

declare(strict_types=1);
namespace ChitChat\Theme\Package;

use Normalizer;

/**
 * The text rules for a theme package (#462, spec section 3): valid UTF-8, normalised to NFC
 * and trimmed, then refused if it holds a control character, a line or paragraph separator,
 * a bidirectional override or isolate, or a zero-width character, so a label can't be made to
 * read differently from what it is. Lengths count code points.
 */
final class ThemeText
{
    /**
     * Cc (controls), U+2028/2029 (line and paragraph separators), U+202A–202E (embeddings and
     * overrides), U+2066–2069 (isolates), U+200B–200D (zero-width space, non-joiner, joiner),
     * U+2060 (word joiner) and U+FEFF (zero-width no-break space).
     */
    private const REFUSED = '/[\p{Cc}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u';

    /**
     * The cleaned text, or a problem message.
     *
     * @return array{0: ?string, 1: ?string} [text, problem]
     */
    public static function clean(mixed $value, int $maxLength, bool $required = true): array
    {
        if (!is_string($value)) {
            return [null, 'must be text'];
        }
        if (!mb_check_encoding($value, 'UTF-8')) {
            return [null, 'must be valid UTF-8'];
        }
        $normal = Normalizer::normalize($value, Normalizer::FORM_C);
        if (!is_string($normal)) {
            return [null, 'must be valid UTF-8'];
        }
        if (preg_match(self::REFUSED, $normal) === 1) {
            return [null, 'must not contain control, direction or zero-width characters'];
        }
        // Unicode spaces (Zs) at either end; controls such as tabs are already refused. Not
        // trim(), which works on bytes and would cut multi-byte characters.
        $text = (string) preg_replace('/^\p{Zs}+|\p{Zs}+$/u', '', $normal);
        if ($text === '') {
            return [null, $required ? 'must not be empty' : 'must not be empty; leave the key out instead'];
        }
        if (mb_strlen($text, 'UTF-8') > $maxLength) {
            return [null, "must be at most {$maxLength} characters"];
        }

        return [$text, null];
    }
}
