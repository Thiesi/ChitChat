<?php

declare(strict_types=1);

namespace ChitChat\Http;

use ChitChat\Auth\SessionManager;

/**
 * The parameters of a lookup that carries what someone typed (#514).
 *
 * POST with a JSON body keeps the typed text out of the request address, and so out of a web
 * server's access log; like every POST it needs the CSRF header. GET with query parameters
 * stays for clients released before the POST form existed. Both forms take the same
 * parameter names and reach the same validation. A POST reads its body only: parameters in
 * its address are ignored.
 *
 * An endpoint calls requireMethod() first and read() after the sign-in check. Most POST
 * endpoints check CSRF before the sign-in; these were GET-only reads that answered a
 * signed-out page with 401, which sends it to sign-in, and they still do in both forms.
 */
final class LookupInput
{
    /** @param ?array<string, mixed> $body the JSON object of a POST; null reads the query string */
    private function __construct(private readonly ?array $body)
    {
    }

    /** GET or POST; anything else is a 405 that names both. */
    public static function requireMethod(): void
    {
        Request::requireMethod('GET', 'POST');
    }

    /** The current request's parameters. A POST must carry the session's CSRF token. */
    public static function read(): self
    {
        self::requireMethod();
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            return self::fromQuery();
        }
        SessionManager::requireCsrf(Request::csrfHeader());

        return self::fromBody(Request::json());
    }

    public static function fromQuery(): self
    {
        return new self(null);
    }

    /** @param array<string, mixed> $body */
    public static function fromBody(array $body): self
    {
        return new self($body);
    }

    public function string(string $key): string
    {
        return $this->body === null ? Request::queryString($key) : Request::string($this->body, $key);
    }

    public function optionalString(string $key): ?string
    {
        return $this->body === null ? Request::optionalQueryString($key) : Request::optionalString($this->body, $key);
    }

    public function integer(string $key): int
    {
        return $this->body === null ? Request::queryInteger($key) : Request::integer($this->body, $key);
    }

    public function optionalInteger(string $key): ?int
    {
        return $this->body === null ? Request::optionalQueryInteger($key) : Request::optionalInteger($this->body, $key);
    }
}
