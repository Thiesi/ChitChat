<?php

declare(strict_types=1);
namespace ChitChat\View;

use ChitChat\Admin\SignInDescriptionService;

/**
 * The installation's own description on the sign-in page (#429), rendered by
 * the server so it is in the page's first HTML (search engines and app-store
 * reviewers read it without scripts). A sibling after .auth-card; auth.css
 * places it from :has(> .auth-description), so nothing changes without one.
 *
 * Every piece of text is escaped. Blank lines separate paragraphs; a single
 * line break inside a paragraph becomes <br>. The heading is page chrome in
 * the interface language; the text carries its own `lang`.
 */
final class SignInDescription
{
    /**
     * @param ?array{text:string, lang:string} $description
     * @param string $appName the application name, as text (escaped here)
     */
    public static function html(?array $description, string $appName): string
    {
        if ($description === null) {
            return '';
        }
        $paragraphs = SignInDescriptionService::paragraphs($description['text']);
        if ($paragraphs === []) {
            return '';
        }
        $lang = in_array($description['lang'], SignInDescriptionService::LANGUAGES, true) ? $description['lang'] : 'en';
        $body = '';
        foreach ($paragraphs as $lines) {
            $body .= '<p>' . implode('<br>', array_map(self::escape(...), $lines)) . '</p>';
        }

        return '<section class="auth-description" aria-labelledby="auth-description-title">'
            . '<h2 id="auth-description-title" class="auth-description-title">About ' . self::escape($appName) . '</h2>'
            . '<div class="auth-description-text" lang="' . $lang . '">' . $body . '</div></section>';
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
