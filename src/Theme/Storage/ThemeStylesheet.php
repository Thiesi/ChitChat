<?php

declare(strict_types=1);
namespace ChitChat\Theme\Storage;

use ChitChat\Theme\Package\ThemePackageValidator;
use ChitChat\Theme\ThemeAssets;
use ChitChat\Theme\ThemeHeaderFrame;
use UnexpectedValueException;

/**
 * The stylesheet an installation theme is served as (#462 PR 4, spec section 4). Built only
 * from StoredTheme's typed values: colours as #rrggbb, numbers through one formatter, whole
 * pixels as integers, cases and fallbacks from fixed sets, and ChitChat's own font family
 * names. No string from the package is ever written into it.
 *
 * The colour tokens sit on :root:not([data-scheme]) (dark, or the only mode) and, for a theme
 * with a light mode, :root[data-theme="light"]:not([data-scheme]), so a member's chosen
 * built-in scheme still wins. Type and shape tokens apply under every scheme: a scheme is
 * colours only.
 */
final class ThemeStylesheet
{
    /**
     * The generator's version, part of the stylesheet's address. Browsers cache the stylesheet
     * as immutable, so bump this whenever a release changes what render() writes.
     */
    public const VERSION = 3;

    private const FALLBACK_STACKS = [
        'sans-serif' => 'ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif',
        'serif' => 'ui-serif, Georgia, Cambria, "Times New Roman", serif',
        'monospace' => 'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace',
    ];
    private const ROLE_TOKENS = [
        'body' => ['font' => '--body-font', 'weight' => '--body-weight'],
        'display' => ['font' => '--display-font', 'weight' => '--display-weight', 'case' => '--display-case', 'tracking' => '--display-tracking'],
        'control' => ['font' => '--control-font', 'weight' => '--control-weight', 'case' => '--control-case', 'tracking' => '--control-tracking'],
        'machine' => ['font' => '--machine-font', 'tracking' => '--machine-tracking'],
    ];

    private function __construct()
    {
    }

    public static function render(StoredTheme $theme): string
    {
        $css = "/* ChitChat installation theme, revision {$theme->revision}. Generated; values only. */\n";
        foreach ($theme->fonts as $index => $font) {
            foreach ($font['files'] as $file) {
                $css .= '@font-face { font-family: "' . self::family($index + 1) . '"; '
                    . 'src: url("' . ThemeAssets::fontUrl($theme->revision, $file['ordinal']) . '") format("woff2"); '
                    . 'font-weight: ' . $file['min'] . ($file['max'] !== $file['min'] ? ' ' . $file['max'] : '') . '; '
                    . "font-style: normal; font-display: swap; }\n";
            }
        }

        $dark = in_array('dark', $theme->modes, true) ? 'dark' : 'light';
        $css .= ":root:not([data-scheme]) {\n" . self::colours($theme->colors[$dark]) . "}\n";
        if ($dark === 'dark' && in_array('light', $theme->modes, true)) {
            $css .= ":root[data-theme=\"light\"]:not([data-scheme]) {\n" . self::colours($theme->colors['light']) . "}\n";
        }

        $tokens = '';
        foreach ($theme->type as $role => $values) {
            $names = self::ROLE_TOKENS[$role] ?? throw new UnexpectedValueException('Unknown type role.');
            if (isset($values['font'])) {
                $fallback = $theme->fonts[$values['font'] - 1]['fallback'] ?? throw new UnexpectedValueException('Unknown font.');
                $tokens .= "  {$names['font']}: \"" . self::family($values['font']) . '", ' . self::FALLBACK_STACKS[$fallback] . ";\n";
            }
            if (isset($values['weight'], $names['weight'])) {
                $tokens .= "  {$names['weight']}: " . $values['weight'] . ";\n";
            }
            if (isset($values['case'], $names['case'])) {
                $tokens .= "  {$names['case']}: " . ($values['case'] === 'uppercase' ? 'uppercase' : 'none') . ";\n";
            }
            if (isset($values['tracking'], $names['tracking'])) {
                $tokens .= "  {$names['tracking']}: " . self::number($values['tracking']) . "em;\n";
            }
        }
        foreach ($theme->shape as $radius => $value) {
            $tokens .= "  --{$radius}: " . ($value === 'pill' ? '999px' : self::number((float) $value) . 'rem') . ";\n";
        }
        if ($tokens !== '') {
            $css .= ":root {\n{$tokens}}\n";
        }
        $css .= self::frame($theme->header?->frame);
        // The theme takes Lantern's place in Appearance (#462 PR 5): its swatch there, in the
        // theme's own colours whatever scheme the page wears.
        $swatch = $theme->colors[$dark];
        $css .= '.scheme-swatch[data-swatch="lantern"] { background: linear-gradient(135deg, '
            . $swatch['signature'] . ' 50%, ' . $swatch['ground'] . " 50%); }\n";

        return $css;
    }

    /**
     * The header's frame as the values app.css lays the bar out with: whole pixels, and one
     * media query for the smaller mark of a narrow window.
     */
    private static function frame(?ThemeHeaderFrame $frame): string
    {
        if ($frame === null) {
            return '';
        }
        $css = ":root {\n  --parent-frame-width: {$frame->width}px;\n  --parent-frame-padding: {$frame->padding}px;\n"
            . "  --parent-mark-top: {$frame->top}px;\n}\n";
        if ($frame->narrowMaxWidth !== null && $frame->narrowMarkHeight !== null) {
            $css .= "@media (max-width: {$frame->narrowMaxWidth}px) {\n  :root { --parent-mark-height: {$frame->narrowMarkHeight}px; }\n}\n";
        }

        return $css;
    }

    /**
     * A CSS number: fixed-point, at most four decimals, no exponent, no "-0". tracking -0.00001
     * must never print as -1.0E-5, which CSS would read as something else entirely.
     */
    public static function number(float $value): string
    {
        if (!is_finite($value)) {
            throw new UnexpectedValueException('A CSS number must be finite.');
        }
        $text = rtrim(rtrim(sprintf('%.4F', $value), '0'), '.');

        return $text === '-0' || $text === '' ? '0' : $text;
    }

    /** @param array<string, string> $colours */
    private static function colours(array $colours): string
    {
        $lines = '';
        foreach (ThemePackageValidator::ROLES as $role) {
            if (!isset($colours[$role])) {
                continue;
            }
            if (preg_match('/^#[0-9a-f]{6}\z/', $colours[$role]) !== 1) {
                throw new UnexpectedValueException('Invalid colour.');
            }
            $lines .= "  --{$role}: {$colours[$role]};\n";
        }

        return $lines;
    }

    private static function family(int $font): string
    {
        return 'ChitChat Theme Font ' . $font;
    }
}
