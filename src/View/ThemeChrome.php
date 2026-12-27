<?php

declare(strict_types=1);
namespace ChitChat\View;

use ChitChat\Theme\Package\ThemeUrl;
use ChitChat\Theme\ThemeLink;
use ChitChat\Theme\ThemePresentation;
use InvalidArgumentException;

/**
 * What an installation theme adds around ChitChat's pages (#462, spec 5): the parent-site
 * bar, the footer line and the line above the sign-in lockup. Without a theme, or without
 * that part, each renders nothing.
 *
 * Every string comes from an operator's theme package, so everything here is escaped, and
 * this class checks again what the package validator checks: an address that isn't https
 * loses its link (the words stay), a mark that isn't a path on this site drops the bar,
 * and a language that isn't a language tag is left out. Kept small and on its own so the
 * whole render path can be reviewed in one place.
 */
final class ThemeChrome
{
    /** Where a bar sits: a page of its own, the sign-in screen, or after the app's skip link. */
    public const PLACES = ['page', 'auth', 'shell'];

    public static function parentBar(?ThemePresentation $theme, string $place = 'page'): string
    {
        if (!in_array($place, self::PLACES, true)) {
            throw new InvalidArgumentException('Unknown parent bar place.');
        }
        $header = $theme?->header;
        if ($header === null || !self::isLocalPath($header->mark)) {
            return '';
        }
        $image = '<img src="' . self::escape($header->mark) . '" alt="' . self::escape($header->alt) . '" height="48">';
        $mark = self::isHttps($header->href)
            ? '<a class="parent-bar-mark" href="' . self::escape($header->href) . '">' . $image . '</a>'
            : '<span class="parent-bar-mark">' . $image . '</span>';
        $link = $header->link !== null && self::isHttps($header->link->href) && trim($header->link->label) !== ''
            ? '<a class="parent-bar-link" href="' . self::escape($header->link->href) . '">' . self::escape($header->link->label) . '</a>'
            : '';

        // A theme with a frame gets two wrappers, which app.css lays out: one keeps a
        // scrollbar's room on every page, the other is the centred frame.
        return $header->frame === null
            ? '<header class="parent-bar" data-place="' . $place . '">' . $mark . $link . '</header>'
            : '<header class="parent-bar" data-place="' . $place . '" data-frame><div class="parent-bar-room"><div class="parent-bar-frame">'
                . $mark . $link . '</div></div></header>';
    }

    public static function footerLine(?ThemePresentation $theme): string
    {
        $footer = $theme?->footer;
        if ($footer === null) {
            return '';
        }
        $parts = [trim(self::escape($footer->lead) . ' ' . self::link($footer->parent))];
        if ($footer->note !== null && trim($footer->note) !== '') {
            $parts[] = self::escape($footer->note);
        }
        foreach ($footer->links as $link) {
            if (self::isHttps($link->href) && trim($link->label) !== '') {
                $parts[] = self::link($link);
            }
        }

        // A block span inside PoweredBy's paragraph, so it sits with ChitChat's line in every layout;
        // its parts are footer items, so a separator never starts a line (#485).
        return '<span class="theme-footer">' . PoweredBy::items($parts) . '</span>';
    }

    public static function signInEyebrow(?ThemePresentation $theme): string
    {
        $text = trim($theme->signInEyebrow ?? '');

        return $text === '' ? '' : '<p class="sign-in-eyebrow">' . self::escape($text) . '</p>';
    }

    /** The words, linked only to an https address, with the language when it is a tag. */
    private static function link(ThemeLink $link): string
    {
        $label = self::escape($link->label);
        if (!self::isHttps($link->href)) {
            return $label;
        }
        // \z, not $: $ also matches before a trailing newline. Escaped anyway.
        $lang = $link->lang !== null && preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{1,8})*\z/', $link->lang) === 1
            ? ' lang="' . self::escape($link->lang) . '"'
            : '';

        return '<a href="' . self::escape($link->href) . '"' . $lang . '>' . $label . '</a>';
    }

    /**
     * An absolute https address: printable ASCII only (an international host must be punycode),
     * no backslash, no credentials, and a DNS host with an optional port (ThemeUrl's rule).
     */
    private static function isHttps(string $url): bool
    {
        if (preg_match('/^[\x21-\x7E]+\z/', $url) !== 1 || str_contains($url, '\\')) {
            return false;
        }
        $parts = parse_url($url);

        return is_array($parts)
            && strtolower($parts['scheme'] ?? '') === 'https'
            && ThemeUrl::hasDnsHost($parts)
            && !isset($parts['user'])
            && !isset($parts['pass']);
    }

    /** A path on this site: one leading slash, no scheme-relative "//", no spaces or controls. */
    private static function isLocalPath(string $path): bool
    {
        // \z, not $: $ also matches before a trailing newline.
        return preg_match('#^/(?![/\\\\])[^\s\x00-\x1F\x7F\\\\]*\z#', $path) === 1;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
