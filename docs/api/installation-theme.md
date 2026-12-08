# Installation theme

An installation theme (#462) makes the web client look like part of the site it belongs to. A Super-Administrator uploads a theme package; it is validated, stored in the database (so ordinary backups include it) and served from ChitChat's own origin. At most one theme is active. Without one, every page is ChitChat's built-in look, Lantern. The native API carries no theme data.

Building a package, its format and the font licence duty are described for operators in [INSTALL.md › Installation themes](../../INSTALL.md#installation-themes); requirements, backups and troubleshooting in [`docs/operations/installation-theme.md`](../operations/installation-theme.md); the full validation rules are in the #462 spec.

## Admin API

All four require a signed-in Super-Administrator (403 `forbidden` otherwise). Upload and removal also require CSRF and current privileged step-up (403 `step_up_required`), as for the installation icon, and share the `installation_theme_update` rate limit (20 attempts per hour per actor, refusals included).

- `GET /api/v1/admin/settings/theme/get.php` returns `{installation_theme: description | null, upload_policy: {enabled, reason, max_bytes}}`. `upload_policy.enabled` says whether this server can take an upload now; when it can't, `reason` is `extensions` (the `zip`, `intl` or GD-with-WebP PHP extensions are missing) or `upload_limit` (PHP's upload limits leave no room, see below), and `max_bytes` is the largest package it accepts. If a theme is stored but fails its read-back check on this server (for example under an older PCRE, or a damaged row), the answer is `{installation_theme: null, stored_theme_unreadable: true, upload_policy}`: pages show Lantern meanwhile, and removal and upload still work. The flag is absent otherwise. Nothing about the failure is in the response; the server logs the same line pages do.
- `POST /api/v1/admin/settings/theme/upload.php` (multipart, field `package`, a ZIP of at most 4 MB) validates and stores the package as the active theme, replacing any previous one. It returns `{installation_theme: description, changed: bool}`. Uploading the active package again changes nothing but `uploaded_at` and `uploaded_by` (`changed: false`); the theme is addressed by its content. Its rows are stored afresh from the package, so this also repairs a stored copy that no longer reads back.
- `POST /api/v1/admin/settings/theme/remove.php` (JSON `{}`) removes the active theme, if any, and returns `{installation_theme: null}`. Pages show Lantern at once.
- `GET /api/v1/admin/settings/theme/download.php` returns the live theme as a package (`application/zip`, `attachment`), rebuilt from what is stored: the re-serialised `theme.json`, the fonts and licences, and the re-encoded PNG mark as `images/mark.png`. It validates again and uploads as the same theme. 404 `installation_theme_missing` without a theme.

Description:

```json
{
  "revision": "64 lowercase hexadecimal characters",
  "name": "Harbour",
  "version": "2026.12.1",
  "about": "Harbour Collective's look …",
  "modes": ["dark"],
  "uploaded_at": "2026-12-08T12:00:00+00:00",
  "uploaded_by": {"id": 1, "username": "Root"},
  "swatch_mode": "dark",
  "swatches": [{"role": "ground", "value": "#0b0d10"}],
  "fonts": [{"number": 1, "family": "Harbour Sans", "license_url": "/installation-theme-license.php?revision=HASH&license=1"}],
  "font_roles": {"display": 1, "body": 2, "machine": 3},
  "header": {"alt": "Harbour Collective", "mark_url": "/installation-theme-mark.php?revision=HASH"},
  "footer": true
}
```

`font_roles` gives the font number each role uses, or null for Lantern's font in that role. A font's `family` is the package's own name for it, for showing as text; the stylesheet never uses it. Fonts that share a licence share its `license_url`. `swatches` lists ground, surface, text, signature, live and mention in `swatch_mode` (dark, or light for a light-only theme).

### Refusals

A package that fails validation gets 422 with every problem, not only the first:

```json
{"error": {"code": "theme_package_refused", "message": "The theme package was refused.",
  "problems": [{"key": "colors.dark", "message": "text-muted on surface = 3.12, needs 4.5"}]}}
```

At most 50 problems are listed, then one `theme package: and N more problems`. Keys can contain archive entry names chosen by whoever built the package: show keys and messages as text only, never as HTML.

The same 422 answers a package that is larger than 8 MB once stored (the re-serialised `theme.json`, the mark as PNG and every font and licence), which the validator can't see in advance: `{"key": "theme package", "message": "is larger than 8 MB once stored …"}`.

Upload size: the largest accepted package is min(4 MiB, positive `upload_max_filesize`, positive `post_max_size` minus 64 KiB), the same rule as the installation icon; nonpositive PHP limits mean unlimited. A full 4 MiB package needs `upload_max_filesize` of at least `4M` and `post_max_size` of at least `5M`, which an installation accepting the default 10 MiB attachments already has. A file over PHP's limits, or a `Content-Length` above `post_max_size`, gets 413 `attachment_too_large` with `error.max_bytes`.

Other errors: 413 `theme_package_too_large` for a package over 4 MiB, and 503 `theme_upload_unavailable` when the server lacks the `zip`, `intl` or GD (with WebP) PHP extensions. Serving an active theme needs none of them; downloading needs `zip` (503 `theme_download_unavailable`).

## Served files

Pages that load `tokens.css` add the theme's stylesheet right after it while a theme is active. The `<html>` element carries the theme's presentation switches and, for a light- or dark-only theme, `data-theme-modes`, which `theme.js` applies before paint. HTML pages are `Cache-Control: no-store`, so a page never refers to a removed theme's files.

- `GET /installation-theme-css.php?revision=HASH&v=N`: the generated stylesheet, `text/css; charset=utf-8`. `v` is the stylesheet generator's version: a release that changes the generated CSS bumps it, so cached copies are never reused, and any other `v` gets 404. It holds only typed values from the stored theme (colours, numbers, fixed font stacks and ChitChat's own font family names), never text from the package.
- `GET /installation-theme-font.php?revision=HASH&file=N`: font file N (1–6), `font/woff2`.
- `GET /installation-theme-mark.php?revision=HASH`: the re-encoded mark, `image/png`.
- `GET /installation-theme-license.php?revision=HASH&license=N`: licence N (1–3), `text/plain; charset=utf-8`.

Font files and licences are each stored once and numbered by first use in `theme.json`, so fonts can share a licence (one OFL for a regular and an italic font) or a font file.

They never start a session. Only the active revision is served: a stale or unknown revision, or a file that doesn't exist, gets 404 with `Cache-Control: no-store`. Successful responses send `Cache-Control: public, max-age=31536000, immutable`, an `ETag` (304 for a match), `X-Content-Type-Options: nosniff`, `Cross-Origin-Resource-Policy: same-origin` and `Content-Security-Policy: default-src 'none'; sandbox`. GET and HEAD only (405 otherwise). The page CSP is unchanged: `style-src`, `font-src` and `img-src` are `'self'`.

## Audit

- `installation_theme.uploaded`: name, version, revision, previous revision, and whether it was the same package again (`unchanged`).
- `installation_theme.removed`: the removed revision.
