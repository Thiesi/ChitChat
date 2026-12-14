<?php

declare(strict_types=1);

namespace ChitChat\SearchEngines;

use ChitChat\Config;
use ChitChat\Database;
use ChitChat\Http\ApiException;
use ChitChat\Policy\PolicyService;
use ChitChat\View\PolicyLinks;
use DateTimeImmutable;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Whether search engines may index the installation's public pages (#504), and the two
 * answers that follow from it: /robots.txt and /sitemap.xml.
 *
 * Every PHP response carries `X-Robots-Tag: noindex` (SecurityHeaders). Only the
 * indexable public pages, the front page and a hosted policy document, take it off again
 * through allowIndexing(), and only when the setting is 'index' or not chosen yet.
 */
final class SearchEngines
{
    public const INDEX = 'index';
    public const KEEP_OUT = 'keep_out';
    public const MODES = [self::INDEX, self::KEEP_OUT];
    public const MAXIMUM_EXTRA_PATHS = 10;
    public const MAXIMUM_PATH_LENGTH = 200;

    /** The paths ChitChat answers here, ahead of its 404 page. */
    public const ROBOTS_PATH = '/robots.txt';
    public const SITEMAP_PATH = '/sitemap.xml';

    /**
     * What a crawler needs to render the front page, in index mode. A trailing `$` keeps the
     * exact address only; the others carry a revision in the query.
     */
    private const RENDER_RESOURCES = [
        '/assets/',
        '/favicon.svg$',
        '/favicon.ico$',
        '/apple-touch-icon.png$',
        '/apple-touch-icon-precomposed.png$',
        '/manifest.php$',
        '/installation-icon.php',
        '/installation-theme-css.php',
        '/installation-theme-font.php',
        '/installation-theme-mark.php',
    ];

    /** @var array{mode: ?string, extra_paths: list<string>}|null */
    private static ?array $settings = null;

    /** One connection per request for the setting and the documents. */
    private static ?PDO $pdo = null;

    private static function connection(Config $config): PDO
    {
        return self::$pdo ??= Database::connect($config);
    }

    /**
     * The setting as stored: 'index', 'keep_out', or null when nobody has chosen yet.
     *
     * @return array{mode: ?string, extra_paths: list<string>}
     */
    public static function settings(Config $config): array
    {
        if (self::$settings !== null) {
            return self::$settings;
        }
        $statement = self::connection($config)
            ->query('SELECT search_engines, search_engine_extra_paths FROM system_settings WHERE id = 1');
        $row = $statement === false ? false : $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new RuntimeException('System settings are missing.');
        }
        $mode = in_array($row['search_engines'], self::MODES, true) ? $row['search_engines'] : null;

        return self::$settings = ['mode' => $mode, 'extra_paths' => self::parseTextArray($row['search_engine_extra_paths'])];
    }

    /** For tests that change the setting between requests in one process. */
    public static function forget(): void
    {
        self::$settings = null;
        self::$pdo = null;
    }

    /**
     * The mode in effect: 'index' needs APP_ORIGIN for absolute URLs, and is 'keep_out'
     * without it. Null while nobody has chosen.
     */
    public static function effectiveMode(Config $config, ?string $stored): ?string
    {
        if ($stored === self::INDEX && $config->applicationOrigin === '') {
            return self::KEEP_OUT;
        }

        return $stored;
    }

    /**
     * Called by an indexable public page before it sends anything: takes off the
     * `X-Robots-Tag: noindex` every response starts with, unless the installation keeps
     * search engines out. Only at the page's one address: the exact path, no query string,
     * no extra path segments and no doubled slashes; every variant stays marked. If the
     * setting can't be read, the page stays marked too.
     */
    public static function allowIndexing(Config $config, string $canonicalPath): void
    {
        if (!self::atCanonicalAddress($_SERVER, $canonicalPath)) {
            return;
        }
        try {
            $mode = self::effectiveMode($config, self::settings($config)['mode']);
        } catch (Throwable) {
            return;
        }
        if ($mode !== self::KEEP_OUT && !headers_sent()) {
            header_remove('X-Robots-Tag');
        }
    }

    /** @param array<string, mixed> $server */
    public static function atCanonicalAddress(array $server, string $canonicalPath): bool
    {
        $uri = is_string($server['REQUEST_URI'] ?? null) ? $server['REQUEST_URI'] : '';

        return $uri === $canonicalPath;
    }

    /** The absolute address of a page, or null without APP_ORIGIN. */
    public static function canonicalUrl(Config $config, string $path): ?string
    {
        $origin = self::origin($config);

        return $origin === '' ? null : $origin . $path;
    }

    /**
     * APP_ORIGIN as Config normalised it (lowercase scheme and host, no default port), without
     * the one trailing slash it may keep. Never the raw environment.
     */
    public static function origin(Config $config): string
    {
        return rtrim($config->applicationOrigin, '/');
    }

    /** Answers /robots.txt or /sitemap.xml and ends the request. */
    public static function respond(Config $config, string $path): never
    {
        try {
            $settings = self::settings($config);
            $mode = self::effectiveMode($config, $settings['mode']);
            $body = $path === self::ROBOTS_PATH
                ? self::robots($mode, self::hostedPolicyPaths($config), $settings['extra_paths'], self::origin($config))
                : ($mode === self::INDEX
                    ? self::sitemap(self::origin($config), self::hostedPolicyPages($config), $settings['extra_paths'])
                    : null);
        } catch (Throwable) {
            // Crawlers treat a server error here as "try again later", not as permission.
            http_response_code(503);
            header('Retry-After: 300');
            header('Content-Type: text/plain; charset=utf-8');
            echo "Temporarily unavailable.\n";
            exit;
        }
        if ($body === null) {
            \ChitChat\View\StatusPage::respond(404, \ChitChat\View\StatusPage::applicationName($config), \ChitChat\Theme\ThemePresentation::current($config));
            exit;
        }
        header($path === self::ROBOTS_PATH ? 'Content-Type: text/plain; charset=utf-8' : 'Content-Type: application/xml; charset=utf-8');
        echo $body;
        exit;
    }

    /**
     * robots.txt for a mode, or null for "not chosen" (no file, as before #504).
     *
     * 'index' is an allow-list: everything is disallowed except the front page, the hosted
     * policy pages, what the front page needs to render, and the additional public pages.
     * Longest match wins, so `Allow: /$` opens `/` and nothing below it, and a `$` keeps
     * query variants (`?embedded=1`, app states) out.
     *
     * 'keep_out' lets every ChitChat page be crawled, so that its noindex is seen; the
     * additional pages, which ChitChat can't mark, are disallowed instead.
     *
     * @param list<string> $policyPaths
     * @param list<string> $extraPaths
     */
    public static function robots(?string $mode, array $policyPaths, array $extraPaths, string $origin): ?string
    {
        if ($mode === null) {
            return null;
        }
        $lines = ['User-agent: *'];
        if ($mode === self::KEEP_OUT) {
            foreach ($extraPaths as $path) {
                $lines[] = 'Disallow: ' . $path . '$';
            }
            if ($extraPaths === []) {
                $lines[] = 'Disallow:';
            }

            return implode("\n", $lines) . "\n";
        }
        $lines[] = 'Disallow: /';
        $lines[] = 'Allow: /$';
        foreach ([...$policyPaths, ...$extraPaths] as $path) {
            $lines[] = 'Allow: ' . $path . '$';
        }
        foreach (self::RENDER_RESOURCES as $resource) {
            $lines[] = 'Allow: ' . $resource;
        }
        $lines[] = '';
        $lines[] = 'Sitemap: ' . $origin . self::SITEMAP_PATH;

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param list<array{path: string, updated_at: ?string}> $policyPages
     * @param list<string> $extraPaths
     */
    public static function sitemap(string $origin, array $policyPages, array $extraPaths): string
    {
        $entries = [['path' => '/', 'updated_at' => null], ...$policyPages];
        foreach ($extraPaths as $path) {
            $entries[] = ['path' => $path, 'updated_at' => null];
        }
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
        foreach ($entries as $entry) {
            $xml .= '  <url><loc>' . htmlspecialchars($origin . $entry['path'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc>';
            if ($entry['updated_at'] !== null) {
                $xml .= '<lastmod>' . (new DateTimeImmutable($entry['updated_at']))->format(DATE_ATOM) . '</lastmod>';
            }
            $xml .= "</url>\n";
        }

        return $xml . "</urlset>\n";
    }

    /**
     * Checks and tidies the administrator's additional public pages: same-origin paths only,
     * at most ten. Blank lines and repeats are dropped.
     *
     * @param list<mixed> $paths
     * @return list<string>
     */
    public static function normalizeExtraPaths(array $paths): array
    {
        $kept = [];
        foreach ($paths as $path) {
            if (!is_string($path)) {
                throw self::invalid('Each additional public page must be a path.');
            }
            $path = trim($path);
            if ($path === '' || in_array($path, $kept, true)) {
                continue;
            }
            $problem = self::pathProblem($path);
            if ($problem !== null) {
                throw self::invalid(sprintf('%s: %s', mb_strimwidth($path, 0, 60, '…', 'UTF-8'), $problem));
            }
            $kept[] = $path;
        }
        if (count($kept) > self::MAXIMUM_EXTRA_PATHS) {
            throw self::invalid(sprintf('List at most %d additional public pages.', self::MAXIMUM_EXTRA_PATHS));
        }

        return $kept;
    }

    /**
     * search_engine_extra_paths from a request body: absent leaves the list unchanged (null).
     *
     * @param array<string, mixed> $payload
     * @return ?list<mixed>
     */
    public static function extraPathsFromPayload(array $payload): ?array
    {
        if (!array_key_exists('search_engine_extra_paths', $payload)) {
            return null;
        }
        $value = $payload['search_engine_extra_paths'];
        if (!is_array($value) || !array_is_list($value)) {
            throw new ApiException(400, 'validation_error', 'search_engine_extra_paths must be a list of paths.');
        }

        return $value;
    }

    private static function pathProblem(string $path): ?string
    {
        if (strlen($path) > self::MAXIMUM_PATH_LENGTH) {
            return sprintf('a path has at most %d characters.', self::MAXIMUM_PATH_LENGTH);
        }
        if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return 'start with a single / (a path on this server, not an address).';
        }
        if ($path === '/') {
            return 'the front page is listed already.';
        }
        // RFC 3986 path characters, without * and $, which robots.txt reads as patterns, without
        // "," (one list separator fewer to get wrong), and without percent-escapes, so the checks
        // below see the path the web server will.
        if (preg_match('~\A(?:/[A-Za-z0-9\-._\~!&\'()+;=:@]+)+/?\z~D', $path) !== 1) {
            return 'use only letters, digits and - . _ ~ ! & \' ( ) + ; = : @ between slashes: no spaces, commas, percent-escapes, query (?), fragment (#), * or $, and no empty segments.';
        }
        foreach (explode('/', trim($path, '/')) as $segment) {
            if (in_array($segment, ['.', '..'], true)) {
                return 'no . or .. segments.';
            }
        }
        $lower = strtolower($path);
        if (str_starts_with($lower, '/api/') || str_starts_with($lower, '/assets/') || preg_match('~\.php(?:/|\z)~', $lower) === 1
            || in_array($lower, [self::ROBOTS_PATH, self::SITEMAP_PATH], true)) {
            return 'that is one of ChitChat\'s own addresses; its public pages are listed automatically.';
        }

        return null;
    }

    private static function invalid(string $message): ApiException
    {
        return new ApiException(422, 'validation_error', 'Additional public pages: ' . $message);
    }

    /** @return list<string> the paths of the policy pages that are hosted here */
    private static function hostedPolicyPaths(Config $config): array
    {
        return array_column(self::hostedPolicyPages($config), 'path');
    }

    /**
     * Read directly, not through PolicyLinks, which reads a failure as "no document": a
     * robots.txt without the documents' Allow lines would be cached by crawlers for a day.
     * A failure here is a 503.
     *
     * @return list<array{path: string, updated_at: ?string}>
     */
    private static function hostedPolicyPages(Config $config): array
    {
        $policies = new PolicyService(self::connection($config), $config);
        $pages = [];
        foreach ([PolicyLinks::RULES, PolicyLinks::TERMS, PolicyLinks::PRIVACY, PolicyLinks::LEGAL_NOTICE] as $kind) {
            $document = $policies->publicDocument($kind);
            if ($document !== null && $document['source'] === 'hosted') {
                $pages[] = ['path' => PolicyService::HOSTED_PATHS[$kind], 'updated_at' => $document['updated_at']];
            }
        }

        return $pages;
    }

    /** @return list<string> */
    public static function parseTextArray(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_map('strval', $value));
        }
        if (!is_string($value) || $value === '{}' || $value === '') {
            return [];
        }
        // PostgreSQL's text[] output: {a,"b c"}. Validated paths contain no quotes, braces or
        // backslashes, but read the quoted form properly anyway.
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"|([^,{}]+)/', substr($value, 1, -1), $matches, PREG_SET_ORDER);
        $items = [];
        foreach ($matches as $match) {
            $items[] = ($match[1] ?? '') !== '' ? stripcslashes($match[1]) : ($match[2] ?? '');
        }

        return $items;
    }
}
