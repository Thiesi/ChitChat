<?php

declare(strict_types=1);
namespace ChitChat\View;

use ChitChat\Admin\ApplicationNameService;
use ChitChat\Config;
use ChitChat\Theme\ThemeAssets;
use ChitChat\Theme\ThemePresentation;
use ChitChat\Theme\ThemeSwitches;
use DateTimeImmutable;
use Throwable;

/**
 * The public page for one hosted document (/rules.php, /privacy.php,
 * /legal-notice.php, /terms.php): no sign-in, phone-first, both themes,
 * readable measure. External documents redirect to the administrator's page;
 * a missing document is a 404.
 *
 * The page itself (title, heading, dates, links) is in the interface
 * language, English. The document's text carries its own language, and an
 * optional translation follows in a section of its own (#429).
 */
final class PolicyPage
{
    private const TITLES = [
        PolicyLinks::RULES => 'Community rules',
        PolicyLinks::PRIVACY => 'Privacy policy',
        PolicyLinks::LEGAL_NOTICE => 'Legal notice',
        PolicyLinks::TERMS => 'Terms of service',
    ];

    /** A translation's heading, written in the translation's own language. */
    private const TRANSLATION_LABELS = [
        'de' => 'Deutsche Fassung',
        'en' => 'English version',
    ];

    public static function respond(Config $config, string $kind): void
    {
        $document = PolicyLinks::document($config, $kind);
        if ($document === null) {
            http_response_code(404);
            header('Content-Type: text/html; charset=utf-8');
            echo self::notFound($config, $kind);

            return;
        }
        if (($document['source'] ?? 'hosted') === 'external' && is_string($document['url'] ?? null)) {
            header('Location: ' . $document['url'], true, 302);

            return;
        }
        header('Content-Type: text/html; charset=utf-8');
        header('Referrer-Policy: no-referrer');
        $embedded = ($_GET['embedded'] ?? '') === '1';
        // A hosted document is a public page search engines may index (#504), at its one
        // address only; its embedded view, any other variant of the address, a missing one and
        // an external one's redirect stay marked noindex.
        if (!$embedded) {
            \ChitChat\SearchEngines\SearchEngines::allowIndexing($config, \ChitChat\Policy\PolicyService::HOSTED_PATHS[$kind] ?? '');
        }
        echo self::render($config, $kind, $document, $embedded);
    }

    /** @param array<string, mixed> $document */
    public static function render(Config $config, string $kind, array $document, bool $embedded = false): string
    {
        $theme = ThemePresentation::current($config);
        $themeAttributes = ThemeSwitches::attributes($theme);
        $themeStylesheet = ThemeAssets::link($theme);
        $parentBar = ThemeChrome::parentBar($theme);
        $appName = self::escape(ApplicationNameService::resolve($config));
        $title = self::TITLES[$kind] ?? 'Document';
        $html = is_string($document['html'] ?? null) ? $document['html'] : '';
        $lang = self::language($document['lang'] ?? null) ?? 'en';
        [$translationLink, $translation] = self::translation($document['translation'] ?? null, $lang);
        $updated = self::date($document['updated_at'] ?? null);
        $updatedLine = $updated === null ? '' : '<p class="policy-updated">Updated <time datetime="'
            . self::escape((string) $document['updated_at']) . '">' . $updated . '</time></p>';
        $back = $embedded ? '' : '<p class="policy-back"><a class="secondary-button" href="/">← Back to ' . $appName . '</a></p>';
        $footer = PoweredBy::html($config);
        $headAssets = HeadAssets::html(\ChitChat\InstallationIcon\IconService::resolve($config));
        // #504: what a search result shows, and the one address of this page (the embedded
        // view points to it too).
        $description = self::escape(sprintf('%s for %s.', $title, ApplicationNameService::resolve($config)));
        $canonical = \ChitChat\SearchEngines\SearchEngines::canonicalUrl($config, \ChitChat\Policy\PolicyService::HOSTED_PATHS[$kind] ?? '/');
        $canonicalLink = $canonical === null ? '' : "\n  <link rel=\"canonical\" href=\"" . self::escape($canonical) . '">';

        return <<<HTML
<!doctype html>
<html lang="en"{$themeAttributes}>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="light dark">
  <script src="/assets/js/theme.js"></script>
  <title>{$title} · {$appName}</title>
  <meta name="description" content="{$description}">{$canonicalLink}
  <link rel="stylesheet" href="/assets/css/tokens.css">
  {$themeStylesheet}
  <link rel="stylesheet" href="/assets/css/app.css">
{$headAssets}
  <link rel="stylesheet" href="/assets/css/components.css">
  <link rel="stylesheet" href="/assets/css/accessibility.css">
  <link rel="stylesheet" href="/assets/css/rules.css">
</head>
<body>
{$parentBar}
  <main class="policy-page">
    <header class="policy-header">
      <p class="policy-eyebrow">{$appName}</p>
      <h1>{$title}</h1>
      {$updatedLine}
      {$translationLink}
    </header>
    <article class="policy-content" lang="{$lang}">
{$html}
    </article>
    {$translation}
    {$back}
    {$footer}
  </main>
</body>
</html>
HTML;
    }

    private static function notFound(Config $config, string $kind): string
    {
        $theme = ThemePresentation::current($config);
        $themeAttributes = ThemeSwitches::attributes($theme);
        $themeStylesheet = ThemeAssets::link($theme);
        $parentBar = ThemeChrome::parentBar($theme);
        $appName = self::escape(ApplicationNameService::resolve($config));
        $title = self::TITLES[$kind] ?? 'Document';
        $footer = PoweredBy::html($config);
        $headAssets = HeadAssets::html(\ChitChat\InstallationIcon\IconService::resolve($config));

        return <<<HTML
<!doctype html>
<html lang="en"{$themeAttributes}>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="light dark">
  <script src="/assets/js/theme.js"></script>
  <title>Not published · {$appName}</title>
  <link rel="stylesheet" href="/assets/css/tokens.css">
  {$themeStylesheet}
  <link rel="stylesheet" href="/assets/css/app.css">
{$headAssets}
  <link rel="stylesheet" href="/assets/css/rules.css">
</head>
<body>
{$parentBar}
  <main class="policy-page">
    <header class="policy-header">
      <p class="policy-eyebrow">{$appName}</p>
      <h1>{$title}</h1>
    </header>
    <p>{$appName} hasn't published this page.</p>
    <p class="policy-back"><a class="secondary-button" href="/">← Back to {$appName}</a></p>
    {$footer}
  </main>
</body>
</html>
HTML;
    }

    /**
     * The jump link for the header and the translation's section, or two empty
     * strings. The translation's headings sit one level below its own h2.
     *
     * @return array{0:string,1:string}
     */
    private static function translation(mixed $translation, string $documentLang): array
    {
        if (!is_array($translation) || !is_string($translation['html'] ?? null)) {
            return ['', ''];
        }
        $lang = self::language($translation['lang'] ?? null);
        if ($lang === null || $lang === $documentLang) {
            return ['', ''];
        }
        $label = self::TRANSLATION_LABELS[$lang];
        $html = $translation['html'];
        $link = '<p class="policy-translation-link"><a href="#translation" lang="' . $lang . '">' . $label
            . '<span aria-hidden="true"> ↓</span></a></p>';
        $section = '<section id="translation" class="policy-translation" lang="' . $lang . '" aria-labelledby="translation-heading">'
            . "\n      <h2 id=\"translation-heading\">" . $label . "</h2>\n      <div class=\"policy-content\">\n"
            . $html . "      </div>\n    </section>";

        return [$link, $section];
    }

    /** One of the known document languages, or null. */
    private static function language(mixed $value): ?string
    {
        return is_string($value) && array_key_exists($value, self::TRANSLATION_LABELS) ? $value : null;
    }

    private static function date(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($value))->format('j F Y');
        } catch (Throwable) {
            return null;
        }
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
