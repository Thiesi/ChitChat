<?php

declare(strict_types=1);
namespace ChitChat\Theme\Storage;

use ChitChat\Config;
use ChitChat\Database;
use Throwable;

/**
 * Serves the active installation theme's stylesheet, fonts, mark and licences (#462 PR 4,
 * spec section 4). Like the installation icon, these requests never start a PHP session.
 *
 * Every response is keyed by the theme's revision: only the active revision is served, and a
 * stale or unknown one gets a 404, never the current file. Successful responses are cacheable
 * for a year (`immutable`) and carry nosniff, a same-origin resource policy and a CSP of
 * `default-src 'none'; sandbox`. Fonts are font/woff2 and licences text/plain; charset=utf-8:
 * WOFF2 is only checked structurally, so a browser must never be asked to read one as anything
 * else. Needs no PHP extension beyond the core and pdo_pgsql.
 */
final class ThemeAssetResponse
{
    private const REVISION = '/^[0-9a-f]{64}\z/';

    private function __construct()
    {
    }

    /** @param 'css'|'font'|'mark'|'license' $asset */
    public static function respond(Config $config, string $asset): never
    {
        try {
            $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
            if (!in_array($method, ['GET', 'HEAD'], true)) {
                header('Allow: GET, HEAD');
                header('Cache-Control: no-store');
                http_response_code(405);
                exit;
            }
            $revision = $_GET['revision'] ?? null;
            if (!is_string($revision) || preg_match(self::REVISION, $revision) !== 1) {
                self::missing();
            }
            $repository = new ThemeRepository(Database::connect($config));
            [$type, $bytes] = match ($asset) {
                'css' => ['text/css; charset=utf-8', self::stylesheet($repository, $revision)],
                'font' => ['font/woff2', $repository->file($revision, 'font', self::number('file', 6))],
                'mark' => ['image/png', $repository->mark($revision)],
                'license' => ['text/plain; charset=utf-8', $repository->file($revision, 'license', self::number('license', 3))],
            };
            if ($bytes === null) {
                self::missing();
            }
            header('Content-Type: ' . $type);
            header('X-Content-Type-Options: nosniff');
            header('Cross-Origin-Resource-Policy: same-origin');
            header("Content-Security-Policy: default-src 'none'; sandbox");
            header('Cache-Control: public, max-age=31536000, immutable');
            $etag = '"' . hash('sha256', $bytes) . '"';
            header('ETag: ' . $etag);
            $provided = $_SERVER['HTTP_IF_NONE_MATCH'] ?? null;
            if (is_string($provided) && strlen($provided) <= 8192) {
                foreach (explode(',', $provided) as $tag) {
                    if (in_array(trim($tag), ['*', $etag, 'W/' . $etag], true)) {
                        http_response_code(304);
                        exit;
                    }
                }
            }
            header('Content-Length: ' . strlen($bytes));
            if ($method !== 'HEAD') {
                echo $bytes;
            }
            exit;
        } catch (Throwable $exception) {
            error_log('An installation theme file could not be served (' . $exception::class . ').');
            header('Cache-Control: no-store');
            http_response_code(503);
            exit;
        }
    }

    private static function stylesheet(ThemeRepository $repository, string $revision): ?string
    {
        // Another generator version's address is stale too: it was cached as immutable.
        if (($_GET['v'] ?? null) !== (string) ThemeStylesheet::VERSION) {
            return null;
        }
        $theme = $repository->active();

        return $theme !== null && hash_equals($theme->revision, $revision) ? ThemeStylesheet::render($theme) : null;
    }

    /** A file number from the query: 1 to $max, written without sign or leading zero. */
    private static function number(string $name, int $max): int
    {
        $value = $_GET[$name] ?? null;
        if (!is_string($value) || preg_match('/^[1-9]\z/', $value) !== 1 || (int) $value > $max) {
            self::missing();
        }

        return (int) $value;
    }

    private static function missing(): never
    {
        header('Cache-Control: no-store');
        http_response_code(404);
        exit;
    }
}
