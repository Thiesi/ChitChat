# Search engines

ChitChat decides what search engines may index (#504). A Super-Administrator chooses it under **Operational settings › Rules and help › Search engines**. ChitChat then serves `/robots.txt` and `/sitemap.xml` itself and marks every response.

## The public pages

Only these can be indexed:
- the front page `/`, which shows the sign-in page to anyone not signed in;
- `/rules.php`, `/terms.php`, `/privacy.php` and `/legal-notice.php`, each only while its document is written here (hosted). A document that links to another site redirects there, and a missing one answers `404`; neither is listed.

Everything else is never indexable: chats, accounts, administration, the API, attachments and avatars, error pages, and a document's embedded view (`?embedded=1`). Every PHP response carries `X-Robots-Tag: noindex`, whatever the setting. Only the public pages take it off, and only when the setting allows it.

## The setting

| Setting | `/robots.txt` | `/sitemap.xml` | The public pages |
| --- | --- | --- | --- |
| **Let search engines index them** (`index`) | an allow-list (below) | the public pages | no `noindex` |
| **Keep out of search engines** (`keep_out`) | allows all crawling | `404` | `X-Robots-Tag: noindex` |
| **Not chosen yet** (`null`) | `404` | `404` | no `noindex`, as before |

- **New installations start with "Keep out".**
- **An installation that existed before this setting starts "Not chosen yet".** Its public pages behave as before until an administrator chooses. Once chosen, it can't go back.
- **"Let search engines index them" needs `APP_ORIGIN`**, because the sitemap and the canonical links need absolute addresses. Without it the choice is refused. If `APP_ORIGIN` is removed later, the installation behaves as "Keep out".

### With `index`

`robots.txt` disallows everything, then allows only what may be indexed and what the front page needs to render:

```text
User-agent: *
Disallow: /
Allow: /$
Allow: /privacy.php$        (each hosted document)
Allow: /app/privacy$        (each additional public page)
Allow: /assets/
Allow: /favicon.svg$
…                           (the icons, manifest.php and the installation theme's files)

Sitemap: https://chat.example.org/sitemap.xml
```

The longest matching rule wins, so `Allow: /$` opens the front page and nothing under it. The `$` also keeps query variants out, such as `/?mfa=continue` or `/privacy.php?embedded=1`. A page added to ChitChat later stays out until it is listed here.

The sitemap lists the front page, each hosted document (with `<lastmod>` from its last change) and each additional public page.

The front page and the documents also carry a canonical link (`<link rel="canonical">`) on `APP_ORIGIN`, and a meta description. The front page's meta description is the sign-in description (Name and appearance › Sign-in description) if there is one, otherwise "*name* self-hosted browser chat". A document's is "*Title* for *name*."

### With `keep_out`

`robots.txt` lets every ChitChat page be crawled, so that search engines see its `noindex` and drop it from their results:

```text
User-agent: *
Disallow:
```

## Additional public pages

Pages your web server serves at the same address beside ChitChat, for example a static `/about` page or an app's deletion instructions. List them one path per line, at most 10. Each must:
- start with `/`, and be at most 200 characters;
- have no query (`?`), fragment (`#`), `*` or `$`, no `//`, and no `.` or `..` segments.

`/`, `/api/…`, `/assets/…`, `*.php`, `/robots.txt` and `/sitemap.xml` are ChitChat's own and are refused.

- **With `index`**, they're allowed in `robots.txt` and listed in the sitemap.
- **With `keep_out`**, they're disallowed in `robots.txt` (`Disallow: /about$`).

ChitChat never sees requests for these pages, so it **sends no headers for them**. With `keep_out`, a disallowed page that is already in a search engine's index can stay listed as a bare address. To remove it completely, send `X-Robots-Tag: noindex` for it from the web server.

## The web server

`/robots.txt` and `/sitemap.xml` reach ChitChat through the usual fallback: Apache's `FallbackResource /index.php` or nginx's `try_files … /index.php`. No extra rule is needed.

**Anything the web server answers itself takes precedence.** Before you rely on ChitChat's setting, remove:
- a `robots.txt` or `sitemap.xml` file in `public/`;
- an `Alias` or `location` that serves one from elsewhere;
- a vhost-wide `Header set X-Robots-Tag …` (Apache) or `add_header X-Robots-Tag …` (nginx). It would replace ChitChat's header on every page, the public pages included.

Keep them only on an installation that should stay out of search engines whatever the setting says, such as a test instance.

To check, request `/robots.txt` and the front page with `curl -sI`. With `keep_out`, both carry ChitChat's answer: a `robots.txt` that starts `User-agent: *`, and `X-Robots-Tag: noindex` on the front page.
