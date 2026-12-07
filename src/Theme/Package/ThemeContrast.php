<?php

declare(strict_types=1);
namespace ChitChat\Theme\Package;

use RuntimeException;

/**
 * Holds a theme's colours to the shared contrast list, resources/design-contrast-pairs.json
 * (#462, spec section 3), which tests/js/design-contrast.test.js reads too. Every pair is
 * checked in every mode the theme declares, with no exceptions: the built-in schemes' known
 * gaps live in the JS test, not here. Derived colours are computed the way tokens.css does.
 */
final class ThemeContrast
{
    private const FILE = __DIR__ . '/../../../resources/design-contrast-pairs.json';

    /** @var array{fixed: array<string, string>, derived: array<string, array<string, mixed>>, pairs: list<array<string, mixed>>}|null */
    private static ?array $list = null;

    /**
     * @param array<string, string> $colors one mode's roles, each `#rrggbb`; accent-stripe may be absent
     * @return list<ThemeProblem>
     */
    public static function problems(string $mode, array $colors): array
    {
        $list = self::list();
        $problems = [];
        foreach ($list['pairs'] as $pair) {
            if (isset($pair['modes']) && !in_array($mode, (array) $pair['modes'], true)) {
                continue;
            }
            $foreground = self::colour((string) $pair['fg'], $colors, $mode);
            $background = self::colour((string) $pair['bg'], $colors, $mode);
            if ($foreground === null || $background === null) {
                if (!empty($pair['optional'])) {
                    continue;
                }
                throw new RuntimeException("Contrast pair {$pair['fg']} on {$pair['bg']} names an unknown colour.");
            }
            $ratio = self::ratio($foreground, $background);
            $minimum = (float) $pair['min'];
            if ($ratio < $minimum) {
                // Rounded down, so a ratio just under the floor never prints as the floor itself.
                $shown = number_format(floor($ratio * 100) / 100, 2, '.', '');
                $problems[] = new ThemeProblem("colors.{$mode}", "{$pair['fg']} on {$pair['bg']} = {$shown}, needs " . self::number($minimum));
            }
        }

        return $problems;
    }

    /** The WCAG 2 contrast ratio of two `#rrggbb` colours. */
    public static function ratio(string $a, string $b): float
    {
        [$light, $dark] = [self::luminance($a), self::luminance($b)];
        if ($dark > $light) {
            [$light, $dark] = [$dark, $light];
        }

        return ($light + 0.05) / ($dark + 0.05);
    }

    /**
     * A colour from the list: a fixed value, a derived one, or the theme's role. Null when the
     * role is absent (an unset accent stripe).
     *
     * @param array<string, string> $colors
     */
    private static function colour(string $name, array $colors, string $mode): ?string
    {
        $list = self::list();
        if (isset($list['fixed'][$name])) {
            return $list['fixed'][$name];
        }
        $derived = $list['derived'][$name] ?? null;
        if ($derived === null) {
            return $colors[$name] ?? null;
        }
        if (isset($derived['mix'])) {
            /** @var array{0: string, 1: string, 2: float|int} $mix */
            $mix = $derived['mix'];
            $a = self::colour($mix[0], $colors, $mode);
            $b = self::colour($mix[1], $colors, $mode);

            return $a === null || $b === null ? null : self::mix($a, $b, (float) $mix[2]);
        }

        return self::colour((string) ($derived[$mode] ?? ''), $colors, $mode);
    }

    /** color-mix(in srgb, a share, b): each encoded channel mixed and rounded, as the JS test does. */
    private static function mix(string $a, string $b, float $share): string
    {
        $hex = '#';
        foreach ([1, 3, 5] as $offset) {
            $channel = (int) round(hexdec(substr($a, $offset, 2)) * $share + hexdec(substr($b, $offset, 2)) * (1 - $share));
            $hex .= str_pad(dechex($channel), 2, '0', STR_PAD_LEFT);
        }

        return $hex;
    }

    private static function luminance(string $hex): float
    {
        $sum = 0.0;
        foreach ([[1, 0.2126], [3, 0.7152], [5, 0.0722]] as [$offset, $weight]) {
            $channel = hexdec(substr($hex, $offset, 2)) / 255;
            $linear = $channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
            $sum += $weight * $linear;
        }

        return $sum;
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /** @return array{fixed: array<string, string>, derived: array<string, array<string, mixed>>, pairs: list<array<string, mixed>>} */
    private static function list(): array
    {
        if (self::$list === null) {
            $json = file_get_contents(self::FILE);
            $list = is_string($json) ? json_decode($json, true) : null;
            if (!is_array($list) || !is_array($list['pairs'] ?? null) || !is_array($list['fixed'] ?? null) || !is_array($list['derived'] ?? null)) {
                throw new RuntimeException('The shared contrast list is missing or damaged.');
            }
            /** @var array{fixed: array<string, string>, derived: array<string, array<string, mixed>>, pairs: list<array<string, mixed>>} $list */
            self::$list = $list;
        }

        return self::$list;
    }
}
