# Installation theme

An installation theme (#462) makes the web client look like part of the site it belongs to. A Super-Administrator uploads a theme package; it is validated, stored in the database (so ordinary backups include it) and served from ChitChat's own origin. At most one theme is active. Without one, every page is ChitChat's built-in look, Lantern. The native API carries no theme data.

The package format and the validation rules are in the #462 spec; the operator documentation follows with the admin card.

## Admin API

All four require a signed-in Super-Administrator (403 `forbidden` otherwise). Upload and removal also require CSRF and current privileged step-up (403 `step_up_required`), as for the installation icon, and share the `installation_theme_update` rate limit (20 attempts per hour per actor, refusals included).

- `GET /api/v1/admin/settings/theme/get.php` returns `{installation_theme: description | null}`.
- `POST /api/v1/admin/settings/theme/upload.php` (multipart, field `package`, a ZIP of at most 4 MB) validates and stores the package as the active theme, replacing any previous one. It returns `{installation_theme: description, changed: bool}`. Uploading the active package again changes nothing but `uploaded_at` and `uploaded_by` (`changed: false`); the theme is addressed by its content.
- `POST /api/v1/admin/settings/theme/remove.php` (JSON `{}`) removes the active theme, if any, and returns `{installation_theme: null}`. Pages show Lantern at once.
- `GET /api/v1/admin/settings/theme/download.php` returns the live theme as a package (`application/zip`, `attachment`), rebuilt from what is stored: the re-serialised `theme.json`, the fonts and licences, and the re-encoded PNG mark. It validates again and uploads as the same theme. 404 `installation_theme_missing` without a theme.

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
  "fonts": [{"number": 1, "family": "Harbour Sans", "license_url": "/installation-theme-license.php?revision=HASH&font=1"}],
  "font_roles": {"display": 1, "body": 2, "machine": 3},
  "header": {"alt": "Harbour Collective"},
  "footer": true
}
```

`font_roles` gives the font number each role uses, or null for Lantern's font in that role. A font's `family` is the package's own name for it, for showing as text; the stylesheet never uses it. `swatches` lists ground, surface, text, signature, live and mention in `swatch_mode` (dark, or light for a light-only theme).

### Refusals

A package that fails validation gets 422 with every problem, not only the first:

```json
{"error": {"code": "theme_package_refused", "message": "The theme package was refused.",
  "problems": [{"key": "colors.dark", "message": "text-muted on surface = 3.12, needs 4.5"}]}}
```

At most 50 problems are listed, then one `theme package: and N more problems`. Keys can contain archive entry names chosen by whoever built the package: show keys and messages as text only, never as HTML.

Other errors: 413 for a package over 4 MB, and 503 `theme_upload_unavailable` when the server lacks the `zip`, `intl` or GD (with WebP) PHP extensions. Serving an active theme needs none of them; downloading needs `zip` (503 `theme_download_unavailable`).

## Served files

Pages that load `tokens.css` add the theme's stylesheet right after it while a theme is active. The `<html>` element carries the theme's presentation switches and, for a light- or dark-only theme, `data-theme-modes`, which `theme.js` applies before paint. HTML pages are `Cache-Control: no-store`, so a page never refers to a removed theme's files.

- `GET /installation-theme-css.php?revision=HASH`: the generated stylesheet, `text/css; charset=utf-8`. It holds only typed values from the stored theme (colours, numbers, fixed font stacks and ChitChat's own font family names), never text from the package.
- `GET /installation-theme-font.php?revision=HASH&file=N`: font file N (1–6, in manifest order), `font/woff2`.
- `GET /installation-theme-mark.php?revision=HASH`: the re-encoded mark, `image/png`.
- `GET /installation-theme-license.php?revision=HASH&font=N`: font N's licence (1–3), `text/plain; charset=utf-8`.

They never start a session. Only the active revision is served: a stale or unknown revision, or a file that doesn't exist, gets 404 with `Cache-Control: no-store`. Successful responses send `Cache-Control: public, max-age=31536000, immutable`, an `ETag` (304 for a match), `X-Content-Type-Options: nosniff`, `Cross-Origin-Resource-Policy: same-origin` and `Content-Security-Policy: default-src 'none'; sandbox`. GET and HEAD only (405 otherwise). The page CSP is unchanged: `style-src`, `font-src` and `img-src` are `'self'`.

## Audit

- `installation_theme.uploaded`: name, version, revision, previous revision, and whether it was the same package again (`unchanged`).
- `installation_theme.removed`: the removed revision.
