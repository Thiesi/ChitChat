<?php

declare(strict_types=1);
namespace ChitChat\View;

use ChitChat\Config;
use ChitChat\Database;
use ChitChat\Policy\PolicyService;
use Throwable;

/**
 * The installation's public documents as the pages need them (#160): the
 * footer links on every page and the documents behind /rules.php,
 * /privacy.php, /legal-notice.php and /terms.php. This is the only page-side
 * place that reads them, so the service it reads from can change without
 * touching the templates.
 *
 * A document is an array with `source` ('hosted' or 'external'), `url`,
 * `html` and `markdown` (hosted only, the HTML already rendered and sanitised
 * by the server), `lang`, `translation` (null or `lang`, `html`, `markdown`),
 * `version`, `updated_at` and `change_summary`; a missing document is null.
 */
final class PolicyLinks
{
    public const RULES = 'rules';
    public const PRIVACY = 'privacy';
    public const LEGAL_NOTICE = 'legal_notice';
    public const TERMS = 'terms';

    /** Footer order (#429): what you agree to, how your data is handled, who runs the place. */
    private const LABELS = [
        self::RULES => 'Community rules',
        self::TERMS => 'Terms',
        self::PRIVACY => 'Privacy',
        self::LEGAL_NOTICE => 'Legal notice',
    ];

    /** @var array<string, array<string, mixed>|null>|null */
    private static ?array $cache = null;

    /**
     * One document, or null when the installation has not configured it or
     * the documents cannot be read (pages then simply show no link).
     *
     * @return array<string, mixed>|null
     */
    public static function document(Config $config, string $kind): ?array
    {
        return self::all($config)[$kind] ?? null;
    }

    /** The footer links for every configured document, in a fixed order. */
    public static function footerHtml(Config $config): string
    {
        $documents = self::all($config);
        $links = [];
        foreach (self::LABELS as $kind => $label) {
            $url = $documents[$kind]['url'] ?? null;
            if (!is_string($url) || $url === '') {
                continue;
            }
            $links[] = self::link($url, $label, ($documents[$kind]['source'] ?? 'hosted') === 'external');
        }

        return implode('<span class="footer-separator" aria-hidden="true"> · </span>', $links);
    }

    /** @return array<string, array<string, mixed>|null> */
    private static function all(Config $config): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        try {
            self::$cache = self::read($config);
        } catch (Throwable) {
            self::$cache = [];
        }

        return self::$cache;
    }

    /**
     * Reads every document from the policy service; each may be hosted or an
     * external link (#429).
     *
     * @return array<string, array<string, mixed>|null>
     */
    private static function read(Config $config): array
    {
        $service = new PolicyService(Database::connect($config), $config);
        $documents = [];
        foreach (array_keys(self::LABELS) as $kind) {
            $documents[$kind] = $service->publicDocument($kind);
        }

        return $documents;
    }

    private static function link(string $url, string $label, bool $external): string
    {
        $href = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if (!$external) {
            return '<a href="' . $href . '">' . $label . '</a>';
        }

        return '<a href="' . $href . '" rel="noopener">' . $label
            . '<span aria-hidden="true"> ↗</span><span class="visually-hidden"> (opens another site)</span></a>';
    }

    /**
     * Lets tests supply documents without a database; null reads them again.
     *
     * @param array<string, array<string, mixed>|null>|null $documents
     */
    public static function useDocuments(?array $documents): void
    {
        self::$cache = $documents;
    }
}
