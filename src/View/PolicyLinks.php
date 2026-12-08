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

    /**
     * Documents supplied by tests, or null to read from the database.
     *
     * @var array<string, array<string, mixed>|null>|null
     */
    private static ?array $supplied = null;

    /** @var array<string, array{source:string, url:string}|null>|null */
    private static ?array $links = null;

    /** @var array<string, array<string, mixed>|null> */
    private static array $documents = [];

    /**
     * One document as its public page shows it, rendered by the server, or null
     * when the installation has not configured it or it cannot be read. Only
     * the page that shows a document asks for it, so only that one is rendered.
     *
     * @return array<string, mixed>|null
     */
    public static function document(Config $config, string $kind): ?array
    {
        if (self::$supplied !== null) {
            return self::$supplied[$kind] ?? null;
        }
        if (!array_key_exists($kind, self::$documents)) {
            try {
                self::$documents[$kind] = (new PolicyService(Database::connect($config), $config))->publicDocument($kind);
            } catch (Throwable) {
                self::$documents[$kind] = null;
            }
        }

        return self::$documents[$kind];
    }

    /**
     * The footer links for every configured document, in a fixed order, as footer items
     * (PoweredBy::items); with $separatorAfter the last one keeps a separator for what follows.
     */
    public static function footerHtml(Config $config, bool $separatorAfter = false): string
    {
        $documents = self::links($config);
        $links = [];
        foreach (self::LABELS as $kind => $label) {
            $url = $documents[$kind]['url'] ?? null;
            if (!is_string($url) || $url === '') {
                continue;
            }
            $links[] = self::link($url, $label, ($documents[$kind]['source'] ?? 'hosted') === 'external');
        }

        return $links === [] ? '' : PoweredBy::items($links, $separatorAfter);
    }

    /**
     * Where each document is, without rendering any of it (#429 review): the
     * footer is on every page, signed out too, and needs only the addresses.
     *
     * @return array<string, array{source:string, url:string}|null>
     */
    private static function links(Config $config): array
    {
        if (self::$links !== null) {
            return self::$links;
        }
        if (self::$supplied !== null) {
            $links = [];
            foreach (self::$supplied as $kind => $document) {
                $links[$kind] = is_array($document) && is_string($document['url'] ?? null)
                    ? ['source' => (string) ($document['source'] ?? 'hosted'), 'url' => $document['url']] : null;
            }

            return self::$links = $links;
        }
        try {
            self::$links = (new PolicyService(Database::connect($config), $config))->publicLinks();
        } catch (Throwable) {
            self::$links = [];
        }

        return self::$links;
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
        self::$supplied = $documents;
        self::$links = null;
        self::$documents = [];
    }
}
