# Installation theme: operations

An installation theme (#462) gives the web client a site's own colours, type, shapes, header and footer line. Building and uploading a package is described in [INSTALL.md › Installation themes](../../INSTALL.md#installation-themes) and the admin API in [`docs/api/installation-theme.md`](../api/installation-theme.md). This page covers what running one needs and what to check when something goes wrong.

## What it needs

- **Serving needs nothing extra.** The theme is stored in the database and served by ChitChat's own PHP endpoints (`/installation-theme-css.php`, `-font.php`, `-license.php`, `-mark.php`), so no web-server rule, extension or writable directory is involved.
- **Uploading needs the PHP extensions `zip`, `intl` and `gd` with WebP.** Downloading the active package needs `zip`. Without them the admin card says which is missing and offers no upload; an active theme keeps working.
- **Uploading needs PHP upload limits of at least `upload_max_filesize = 4M` and `post_max_size = 5M`.** The largest package ChitChat accepts is the smallest of 4 MiB, `upload_max_filesize` and `post_max_size` minus 64 KiB, the same rule as the installation icon. A server that accepts the default 10 MiB attachments already allows it. A package that PHP accepts but that is larger than that gets 413 `theme_package_too_large`; a file over `upload_max_filesize`, or a request body over `post_max_size`, gets 413 `attachment_too_large`. Both carry `error.max_bytes`. A reverse proxy in front of PHP must allow the same request size (for nginx, `client_max_body_size`).
- **Backups include it.** The theme, its fonts, licences and mark are rows in `installation_themes` and `installation_theme_files`, and `system_settings` names the active one, so a database backup and restore brings the theme back as it was. Nothing on disk needs saving.

Upload and removal are Super-Administrator actions with step-up, audited as `installation_theme.uploaded` and `installation_theme.removed`, and limited to 20 attempts per hour per account (`installation_theme_update`).

## When pages show Lantern although a theme is active

Every page reads the active theme once per request. If that fails for any reason, the page renders ChitChat's built-in look, Lantern, instead of an error, and PHP's error log gets one line per request:

```text
The installation theme could not be read (PDOException); pages show the built-in look.
```

The class in brackets says what failed; the line never contains anything from the theme itself. Common causes:

- **The database was unreachable** (`PDOException`). Pages that need the database fail anyway; the theme line is a side effect. Nothing to do once the database is back.
- **The stored theme failed its read-back check** (`UnexpectedValueException`). Pages check the stored theme against the package rules again on every read, so a row changed outside ChitChat is never served. The admin card then says "The stored theme couldn’t be read on this server" and offers **Remove theme** and, where uploading is available, the upload form; uploading the same package again stores it afresh. The usual innocent cause is the PCRE version below.

### PCRE and newly assigned Unicode characters

Theme text (name, labels, footer line, eyebrow) may not contain unassigned Unicode code points, among other rules. Which code points count as unassigned comes from the Unicode tables in the server's PCRE library, so it depends on the PCRE build PHP uses. Check it with:

```sh
php -r 'echo PCRE_VERSION, PHP_EOL;'
```

A theme uploaded on a server with a newer PCRE may use a character that an older PCRE still treats as unassigned. If the database then moves to a server with the older PCRE (a restore elsewhere, a PHP downgrade, or a PHP build that uses an older system `libpcre2`), the stored text fails the read-back check there, and pages show Lantern with the log line above. Nothing is lost: the theme is still stored, and it is served again as soon as PHP runs with the same or a newer PCRE.

To fix it on the older server instead, choose **Remove theme** on the admin card (removal doesn't read the stored theme, so it works here) and upload a package whose text avoids the new character. Uploading on that server checks the text against its own PCRE, so a package it accepts also reads back there.
