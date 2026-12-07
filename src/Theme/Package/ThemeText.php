<?php

declare(strict_types=1);
namespace ChitChat\Theme\Package;

use Normalizer;

/**
 * The text rules for a theme package (#462, spec section 3): valid UTF-8, normalised to NFC
 * and trimmed. Refused by category, so a label can't be made to read differently from what it
 * is: controls (Cc), format characters (Cf: direction marks and overrides, isolates, zero-width
 * characters, the soft hyphen, invisible operators, tag characters), private use (Co),
 * unassigned code points and noncharacters (Cn), line and paragraph separators (Zl, Zp), and
 * the invisible fillers that aren't Cf (U+115F, U+1160, U+3164, U+FFA0, U+180E), and characters
 * that render blank (U+2800 braille blank, U+034F combining grapheme joiner, U+1D159 and
 * U+1D173–1D17A from the musical symbols). What is left must hold at least one letter, number,
 * symbol or punctuation mark. Lengths count code points.
 *
 * Which code points are unassigned (Cn) depends on the Unicode version of the server's PCRE
 * build: an older build also refuses characters added since.
 */
final class ThemeText
{
    private const REFUSED = '/[\p{Cc}\p{Cf}\p{Co}\p{Cn}\p{Zl}\p{Zp}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{180E}\x{2800}\x{034F}\x{1D159}\x{1D173}-\x{1D17A}]/u';
    private const VISIBLE = '/[\p{L}\p{N}\p{S}\p{P}]/u';

    /**
     * The cleaned text, or a problem message.
     *
     * @return array{0: ?string, 1: ?string} [text, problem]
     */
    public static function clean(mixed $value, int $maxLength): array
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
            return [null, 'must not contain control, direction, invisible or unassigned characters'];
        }
        // Unicode spaces (Zs) at either end; controls such as tabs are already refused. Not
        // trim(), which works on bytes and would cut multi-byte characters.
        $text = (string) preg_replace('/^\p{Zs}+|\p{Zs}+\z/u', '', $normal);
        if ($text === '') {
            return [null, 'must not be empty'];
        }
        if (preg_match(self::VISIBLE, $text) !== 1) {
            return [null, 'must contain at least one visible character'];
        }
        if (mb_strlen($text, 'UTF-8') > $maxLength) {
            return [null, "must be at most {$maxLength} characters"];
        }

        return [$text, null];
    }
}
