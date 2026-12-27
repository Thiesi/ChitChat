# ChitChat installation and operation

This document describes installing and operating the current release; each release's notes in [`docs/releases/`](docs/releases/) list what changed and any upgrade actions. The supported deployment model is one application server backed by PostgreSQL; review the privacy defaults, forward-only migrations, known limitations, backup procedure, authentication configuration, and worker-capacity requirements before serving users.

## Requirements

- PHP 8.2 or newer
- Composer 2
- PostgreSQL 15 or newer
- PHP extensions: `pdo`, `pdo_pgsql`, `json`, `mbstring`, `fileinfo`, `openssl`, and `curl` (needed only if Web Push is enabled)
- Recommended: `gd` with PNG, WebP and FreeType support (Debian/Ubuntu: `php8.x-gd`; check with `php -r 'var_export(gd_info());'`). GD is used for profile pictures, image preview renditions, the installation icon (presets and uploads) and the icon preset that shows the installation name's initial, which needs FreeType. Without GD, ChitChat works normally: it shows initials instead of pictures, offers no previews, keeps the default icon, and the relevant settings explain why. ChitChat re-encodes every uploaded image with GD, so it never serves an uploaded file as-is. A `memory_limit` of at least 256M is recommended for large icon uploads.
- Optional: `zip` and `intl`, together with `gd` with WebP, for uploading an [installation theme](#installation-themes). Serving a theme needs none of them; see [`docs/operations/installation-theme.md`](docs/operations/installation-theme.md).
- Node.js 24 or newer only for CI-equivalent JavaScript and browser tests

The deployed browser client has no Node.js runtime dependency and uses no npm packages. Composer installs the Web Push dependencies (`minishlink/web-push`, its HTTP client and PSR-7 implementation) and `league/commonmark` for bounded, sanitized policy Markdown rendering; see [ADR 0006](docs/architecture/0006-web-push.md) and the [policy API](docs/api/policies.md).

## Setup

1. Create a PostgreSQL database and account.
2. Copy the example environment file:

   ```sh
   cp .env.example .env
   ```

3. Adjust the database values in `.env`.
   Leave `APP_VERSION` unset: the version comes from the deployed release.
   Set it only for a custom build. This keeps `/health.php` and
   `/api/v1/session.php` application.version aligned with the installed source.
4. For plain HTTP local development, keep `SESSION_COOKIE_SECURE=0`. Production HTTPS deployments must use `SESSION_COOKIE_SECURE=1`.
   Set `APP_ORIGIN=https://chat.example.org` to the canonical public scheme, host and optional port (no path).
   This is especially important behind a TLS-terminating proxy: policy discovery and privacy-notification links
   use this origin, and clients such as CCM open the absolute URL directly. Without it, a proxy that does not
   pass `HTTPS=on` to PHP can produce HTTP links. The fallbacks are `OIDC_REDIRECT_ORIGIN`, `WEBAUTHN_ORIGIN`,
   then the validated request Host and direct HTTPS state; forwarded headers are not trusted. HTTP is allowed
   for `APP_ORIGIN` only on localhost/loopback in development or test environments.
5. To enable passkeys, configure a durable relying-party ID and exact browser origin. Production must use HTTPS:

   ```text
   WEBAUTHN_RP_ID=chat.example.org
   WEBAUTHN_ORIGIN=https://chat.example.org
   ```

   Leave both variables unset to keep passkeys disabled. Changing either value after enrollment invalidates the relationship between existing credentials and the installation. See `docs/operations/passkeys.md` before enabling the feature.
6. To enable Web Push, generate a VAPID keypair and set all three values in `.env`:

   ```sh
   npx web-push generate-vapid-keys
   ```

   ```text
   WEB_PUSH_VAPID_PUBLIC_KEY=<generated public key>
   WEB_PUSH_VAPID_PRIVATE_KEY=<generated private key>
   WEB_PUSH_VAPID_SUBJECT=mailto:admin@example.org
   ```

   Leave all three unset to keep Web Push disabled. See `docs/operations/web-push.md` for the dispatch sweep, scheduling, and notification-category details before enabling the feature.
7. To offer authenticator-app (TOTP) codes as a second factor, give ChitChat an encryption key for the stored secrets. The recommended source is a server key ring: run this in a private terminal and copy its two lines into `.env`:

   ```sh
   php bin/totp-key generate
   ```

   ```text
   TOTP_ENCRYPTION_KEYS=<generated key ring>
   TOTP_ACTIVE_KEY_ID=<generated key ID>
   ```

   The output is a secret: don't paste it into tickets, logs or shell history. The alternative is a key generated and stored in the database by a Super-Administrator in Operational settings, which the interface warns about; a server key ring always wins. Without either source, authenticator enrollment simply isn't offered. When you add or change these values on a running installation, reload PHP-FPM so every worker picks them up. Read `docs/operations/totp.md` before choosing, and for rotation and escrow.
8. Install dependencies:

   ```sh
   composer install
   ```

   For a production-like release installation:

   ```sh
   composer install --no-dev --classmap-authoritative
   ```

9. Apply the migrations:

   ```sh
   composer migrate
   ```

10. Ensure the attachment storage directory is writable by the PHP process. By default ChitChat uses `var/uploads`, which is outside the served `public/` tree:

   ```sh
   mkdir -p var/uploads
   chmod 700 var/uploads
   ```

11. Start PHP's built-in server with `public/` as the document root for local evaluation:

    ```sh
    PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:8080 -t public
    ```

12. Open `http://127.0.0.1:8080/`.

For local passkey evaluation use `WEBAUTHN_RP_ID=localhost`, `WEBAUTHN_ORIGIN=http://localhost:8080`, and open that exact origin rather than `127.0.0.1`.

The first account created through the browser becomes Super-Administrator. That account can create the first room and use **Administration** for users, rooms, audit visibility, direct-message inspection policy, optional revision review, administrative-MFA enforcement, operational settings, and system status.

For a production-like single-server deployment, use Nginx and PHP-FPM as described in `docs/operations/nginx-php-fpm.md`; do not use PHP's development server. That Nginx instance must terminate the client's TCP connection directly — see [Do not add another proxy or CDN in front of this Nginx](docs/operations/nginx-php-fpm.md#do-not-add-another-proxy-or-cdn-in-front-of-this-nginx) before placing any CDN, load balancer, or additional reverse proxy in front of it. On NetBSD with rc.d, cron, and Apache 2.4 plus PHP-FPM, follow [`docs/operations/netbsd-apache.md`](docs/operations/netbsd-apache.md) instead; the same rule applies to that Apache instance.

## Upgrading

Migrations are forward-only: there is no down-migration path, and older ChitChat source must not run against a database after newer migrations have been applied. Read the release notes in [`docs/releases/`](docs/releases/) for every release you skip; they list required `.env` changes and one-time actions (for example the single sign-out when registered sessions were introduced, described in `docs/operations/session-registry-upgrade.md`).

1. Stop or drain application writes.
2. Back up PostgreSQL and the complete attachment-storage directory together (`php bin/chitchat-backup`, then `php bin/chitchat-verify-backup`; see `docs/operations/backup-restore.md`).
3. Preserve `.env` and the configured attachment-storage path.
4. Deploy the intended ChitChat release.
   If your `.env` sets `APP_VERSION`, remove it (recommended) or update it to the
   deployed version; an old pin would keep health and client discovery reporting
   the previous release.
5. Run:

   ```sh
   composer install --no-dev --classmap-authoritative
   composer migrate
   composer maintenance:dry-run
   ```

6. Restart long-running processes such as the Web Push listener, and reload PHP-FPM.
7. Review new optional features and settings named in the release notes before enabling them.
8. Verify `/health.php`, `/ready.php`, the `application.version` reported by `/api/v1/session.php`, sign-in (with MFA when enabled), retained room and direct-message history, attachment downloads, SSE through the production reverse proxy, and the Administrator system-status page.

Rollback requires restoring a matching pre-upgrade PostgreSQL and attachment backup.

## Authentication bootstrap

API clients begin by requesting:

```text
GET /api/v1/session.php
```

The response contains a `csrf_token`. Send that value in the `X-CSRF-Token` header for every state-changing request, including registration and login.

It also contains whether public registration is enabled, the direct-message privacy policy, the independently configured message-revision review policy, and current privileged step-up state under `security.privileged_step_up`. Browser clients must disclose that DMs are not end-to-end encrypted, state the active retention period, and state whether administrative inspection is enabled and for which role. The bundled DM interface also discloses that edits and deletions preserve historical bodies until message retention removes them.

The first successfully registered account is promoted to `super_admin` inside the same database transaction that creates it. Concurrent first registrations are serialized by locking the single system-settings row.

### PHP sessions

ChitChat keeps sign-ins in PHP's session store and in its own sign-in registry. A sign-in unused for `SESSION_IDLE_DAYS` days (default `30`, accepted 1-365) ends. Any signed-in request counts as use. Page loads, `/health.php`, `/metrics.php` and static files don't count; the pages' own API calls do. The registry enforces the period itself, so a sign-in ends on time even if PHP's garbage collection or an external cleaner never deletes its session. Maintenance then retires it and deletes its push subscriptions (see [`docs/operations/maintenance.md`, Idle sign-ins](docs/operations/maintenance.md#idle-sign-ins), including the one-time confirmation on installations that existed before `v3.23.0`). Guests keep their own shorter limits (two hours idle, 24 hours at most).

ChitChat also sets PHP's `session.gc_maxlifetime` to the same period before it starts a session. Otherwise `php.ini`'s default of 1440 seconds would delete sessions after 24 minutes idle and sign members out early. PHP renews a session on any API request with its cookie, even a failing one. Its garbage collection runs on a fraction of requests (`session.gc_probability` / `session.gc_divisor`) and then deletes the sessions past that age, so on a quiet installation a session file can outlive the period by a while. That no longer extends the sign-in.

An API request without a session cookie, or with an unknown one, starts a new anonymous session, which is kept like any other. With the default files handler, a client that never returns its cookie (an uptime monitor or a crawler calling `/api/v1/session.php`, say) therefore leaves one session file per API request in `session.save_path` for `SESSION_IDLE_DAYS`. [#491](https://github.com/Thiesi/ChitChat/issues/491) tracks not keeping a session for such requests. Point monitors at `/health.php` or `/ready.php`, which open no session.

Three host settings can still end sign-ins early, by deleting their PHP sessions too soon:

- **External cleaners.** Some distributions turn PHP's own collection off and delete old session files from a cron job that reads `session.gc_maxlifetime` from `php.ini`, not ChitChat's value. Such a cleaner must use at least the same lifetime, or ChitChat needs a `session.save_path` of its own that the cleaner doesn't touch.
- **Pinned pool values.** A PHP-FPM pool can pin `session.save_path` with `php_admin_value`; that doesn't affect the lifetime. It must not pin `session.gc_maxlifetime` that way, because ChitChat can't override a pinned value. If it does pin it, the value must be at least `SESSION_IDLE_DAYS` × 86400 seconds.
- **Shared session directories.** Garbage collection uses the lifetime of whichever application happens to run it, and deletes every session file in that `session.save_path` older than that. Every application that writes sessions to the same path must use the same value, or ChitChat needs a path of its own.

### Password-first MFA

When passkeys are configured, users may enroll one or more credentials under **Account → Passkeys and recovery codes**. The first successful enrollment enables MFA and returns ten one-time recovery codes exactly once. ChitChat stores only their hashes.

A correct password for an MFA-enabled account does not create an authenticated session or record a successful login. It creates a short-lived pending context bound to the account, session version, source IP, CSRF token and expiry. The client then completes a registered passkey assertion or consumes one recovery code through the endpoints documented in `docs/api/mfa.md`.

Account restoration follows the same rule: username and password validate eligibility, but the account remains closure-pending until the second factor succeeds. A cancelled or expired MFA attempt does not cancel closure.

### Native Android passkeys

Set **NATIVE_ANDROID_APPS** to verified package/SHA-256 app-signing certificate
pairs (default **[]**) alongside the existing WebAuthn RP and web origin.
Deploy the exact **/.well-known/assetlinks.json** mapping from the
[Nginx example](docs/operations/nginx-php-fpm.md), including the RP domain if it
differs from the web host. Existing static declarations take precedence.
See [Android trust](docs/operations/passkeys.md#android-credential-manager-trust)
for certificate rotation, Play signing, debug trust and native acceptance.
This keeps password-first MFA and the existing endpoints. No host configuration
is installed by updating the application; the operator deploys and verifies it.

### Privileged step-up

Sensitive actions require recent privileged authentication in addition to session authentication, CSRF, role authorization, and action-specific audits.

Accounts without MFA verify the current password through:

```text
POST /api/v1/step-up.php
X-CSRF-Token: <session token>
Content-Type: application/json

{"password":"current account password"}
```

MFA-enabled accounts must instead use a passkey assertion or one-time recovery code. Direct password step-up is refused for those accounts. The browser automatically chooses the strongest configured method and retries the original protected JSON request exactly once.

`PRIVILEGED_STEP_UP_MAX_AGE_SECONDS` defaults to `600` and accepts 60-3600 seconds. Elevation is bound to the current account, session version and verification method. It expires or is cleared after login rotation, logout, password changes, kicks, bans, administrator resets of the current account, and any other session invalidation.

Incorrect password, passkey and recovery-code attempts are independently audited and bounded by named rate-limit policies. Successful verification creates a separate audit record from the later protected action and never bypasses content, target, policy, reason or authorization checks.

### Sign in with NETWORK XXIII, Google or Twitch

Accounts can connect a sign-in provider on the Account page and then sign in with it. New people can also sign up with a provider: they still choose a ChitChat username, and registration being open, the bot protection and maintenance lockdown apply as for a password sign-up. Such accounts have no password until they set one on the Account page; they confirm sensitive actions by signing in with the provider again in a small window (or with a passkey, if they use MFA), and restore a closing account through the provider. ChitChat uses OpenID Connect with the authorization-code flow, PKCE, a state bound to the browser session, and a nonce bound into the ID token. It requests **only the `openid` scope** and stores the provider plus its stable account identifier (`sub`), **never an email address**, name, or picture. The identifier is not anonymous, which matters for a privacy notice: Google's is the same in every application the person signs in to, Twitch's is the person's public Twitch user ID, which resolves to their Twitch username, and the NETWORK XXIII central login's is a UUID that is the same for every NETWORK XXIII service. ID tokens are verified locally (RS256 signature against the provider's published keys, issuer, audience, expiry, and nonce); the keys are cached for an hour.

Each provider is disabled until configured. Register an application with the provider, use `<OIDC_REDIRECT_ORIGIN>/api/v1/oidc/callback.php` as its redirect URI, and set:

```text
OIDC_REDIRECT_ORIGIN=https://chat.example.org   # defaults to WEBAUTHN_ORIGIN
NETWORKXXIII_OIDC_CLIENT_ID=…
NETWORKXXIII_OIDC_CLIENT_SECRET=…
GOOGLE_OIDC_CLIENT_ID=…
GOOGLE_OIDC_CLIENT_SECRET=…
TWITCH_OIDC_CLIENT_ID=…
TWITCH_OIDC_CLIENT_SECRET=…
```

The sign-in buttons appear in this order: NETWORK XXIII, Google, Twitch.

- NETWORK XXIII (the central login of NETWORK XXIII services, #441): the central login's operators register a confidential client with the authorization-code flow and PKCE (S256), token endpoint authentication `client_secret_post`, the redirect URI above, and the service metadata `nx_service=chitchat`. The central login grants access per service: an account may sign in only if the `nx_services` claim in its ID token lists `chitchat`. Without it, every round trip (sign-in, sign-up, connecting, step-up, restore, and the native app's) is refused with "Your NETWORK XXIII account doesn't have access to ChitChat." and audited as `auth.oidc_service_denied`, with the provider and purpose but no account identifier. The central login serves no profile pictures, so "Use my … picture" isn't offered for it.
- Google: create an OAuth client of type "Web application" in the Google Cloud console; the consent screen needs no scopes beyond `openid`.
- Twitch: register an application in the Twitch developer console with the redirect URI above.

When the central login deletes an account, its account tool calls the forget hook with the account's `sub`:

```sh
php bin/chitchat-oidc-forget networkxxiii <sub>
```

It disconnects that provider account from its ChitChat account and ends every ChitChat sign-in of that account (sessions don't record how they signed in), in one transaction, audited as `account.identity_forgotten`. The ChitChat account itself stays, because it may have a password or another provider; the output says when that was its only way to sign in. A `sub` that no account is connected to changes nothing, so the hook is safe to repeat. Exit status: 0 when forgotten or nothing to forget; 2 for bad arguments only (an unknown provider or an empty or overlong `sub`; don't retry); 1 for anything else, such as a configuration or database error (nothing was changed; retry). It prints the ChitChat account number, never the `sub`. It works for any provider name. Blocking an account centrally doesn't end its existing ChitChat sessions, so the hook is the reliable way to cut access.

When the central login withdraws a grant, its account tool calls the revoke hook with the account's `sub` (#496):

```sh
php bin/chitchat-revoke <sub> chitchat           # access: end every current ChitChat sign-in
php bin/chitchat-revoke <sub> chitchat-uploads   # uploads: remove the upload trust it gave
```

`chitchat` ends every current sign-in of the connected ChitChat account, with its push subscriptions, and stops a second-factor step or an app sign-in that started before it. It blocks nothing: the account tool also calls it to disable an account without removing the grant, and calls nothing to enable it again, so a sign-in that starts afterwards works as soon as the central login lets it through. `chitchat-uploads` removes the upload trust the central login gave; a steward's trust stays. Both are audited. Exit status is as for the forget hook: 0 when done or nothing to do (an unknown `sub`), 2 for bad arguments (don't retry), 1 for anything else (retry). It prints the ChitChat account number, never the `sub`.

Call both hooks with a **clean environment**, for each instance on its own (for example `env -i PATH=/usr/bin:/bin php /home/APPUSER/app/bin/chitchat-revoke <sub> chitchat`). Settings in the environment take precedence over the instance's `.env`, so variables inherited from the account tool or another instance could send the hook to the wrong database.

**Uploads need trust** (Operational settings › Access, #496) is off by default. While it's on, only trusted accounts may send attachments or upload a profile picture; switching it on keeps everyone with an account at that moment able to upload. The central login's `chitchat-uploads` grant makes an account trusted, synced at each sign-in, and stewards can trust any account under People. See [`docs/api/upload-trust.md`](docs/api/upload-trust.md).

Provider sign-in follows the same rules as password sign-in: bans, maintenance lockdown, and multi-factor authentication apply (an account with passkeys still completes its second factor), it is rate-limited per IP address (`oidc_sign_in`), and it is audited. Connecting or disconnecting a provider requires privileged step-up, and an account without a password cannot disconnect its last provider.

Confirming a sensitive action through a provider is as strong as the provider's own sign-in. How much that is depends on the provider. The NETWORK XXIII central login is asked with `prompt=login`, asks for the password (and the authenticator code if the account has one) again, and reports when that happened (`auth_time`), which ChitChat insists is from this attempt; without it, the step-up is refused. Google is asked with `max_age=0`, but its discovery document lists no `auth_time` claim, so confirming through Google proves that the browser currently has a Google session for the connected account, not that Google asked for the password again. Twitch's discovery document lists no `auth_time` either, so ChitChat relies on Twitch's confirmation screen (`force_verify`). A reported `auth_time` from any provider must be from this attempt (#445). For a confirmation that needs a fresh sign-in, members should add a passkey, which then becomes the required method. The server must be able to reach the provider over HTTPS for the token exchange and key download.

## Endpoints

Browser pages:

- `/` serves the chat client (rooms) and the sign-in, registration and guest entry screens.
- `/messages.php` serves direct messages, `/notifications.php` the Activity feed, `/search.php` message search, and `/account.php` the You page (account, security, notifications and push, appearance, export and closure).
- `/moderation.php` serves the moderation queue for eligible moderators.
- `/admin.php`, `/admin-settings.php`, `/admin-status.php`, `/admin-messages.php` and `/admin-message-revisions.php` serve administration, operational settings, system status, direct-message inspection and revision review for the roles that may use them.
- `/restore-account.php`, `/choose-username.php`, `/step-up-complete.php` and `/native-auth.php` serve account restoration, choosing a new username after a moderator requires one, finishing a privileged re-confirmation through Google or Twitch, and the native-app sign-in hand-off.
- `/rules.php`, `/terms.php`, `/privacy.php` and `/legal-notice.php` serve the installation's community rules, terms of service, privacy policy and legal notice when configured (Operational settings → Rules and legal documents).
- `/installation-icon.php` (and `/favicon.ico`, `/apple-touch-icon.png` and `/apple-touch-icon-precomposed.png` through the front controller) serve the installation icon, and `/manifest.php` the web app manifest; `/.well-known/assetlinks.json` serves Android credential association when native apps are configured.

Operational endpoints:

- `/health.php` reports whether the PHP process is alive.
- `/ready.php` verifies that the application can connect to PostgreSQL and use attachment storage.
- `/metrics.php` serves optional bearer-protected Prometheus metrics when explicitly enabled.

The JSON API lives under `/api/v1/`. Its contracts, including authentication, CSRF and step-up requirements, are documented per feature in [`docs/api/README.md`](docs/api/README.md).

## Server-Sent Events

The SSE endpoint holds each connection for approximately 25 seconds and then lets the client reconnect with its last event ID. The reverse proxy timeout must therefore exceed 25 seconds.

Response buffering must be disabled for `/api/v1/events/stream.php`. The application sends `X-Accel-Buffering: no`, but the proxy configuration must also avoid buffering or caching the stream. The endpoint releases the PHP session lock before polling, allowing concurrent requests from the same login session.

Capacity planning must account for one PHP worker per currently open SSE request. The short reconnect window bounds worker lifetime but does not remove that concurrency requirement.

A stream opened with `resume=settled` (the web client's mode, #286; the client contract is in [`docs/api/realtime.md`](docs/api/realtime.md#settled-resume-resumesettled-286)) lets its resume position wait for any open transaction writing `realtime_events`, so a late-committing event isn't skipped. A transaction open that long holds those positions back, and reconnects resend more. The stream logs, at most once a minute per kind and installation:
- `… has been open for N s; settled stream positions wait for it` after 30 seconds;
- `… its start can't be read` when the writer belongs to another database role;
- `… passed a transaction writing realtime_events (pid …, role …, started …)` when, after two minutes, it moves past the writer. If that transaction later commits, its events may not be streamed; they're still in history.

ChitChat ends its own web sessions after 60 seconds idle inside a transaction, so its own sessions never trigger this; the CLI tools keep the server's setting. To cover other sessions too, set it for the role, for example `ALTER ROLE chitchat SET idle_in_transaction_session_timeout = '60s';`.

The check reads other sessions' transaction start from `pg_stat_activity`. That's visible only for sessions of the same database role, or to a role with `pg_read_all_stats` (`GRANT pg_read_all_stats TO chitchat;`). Without it, a writer from another role holds positions back until the two-minute rule applies.

Each stream also maintains a leased row in `sse_connections`. `SSE_CONNECTION_LEASE_SECONDS` defaults to 40 and accepts 20-300 seconds. The stream refreshes the lease every ten seconds, deletes it on a clean close, and lets it expire after an unclean client, worker, or network failure. Maintenance removes expired rows.

CI verifies SSE delivery through real Nginx and PHP-FPM by opening an authenticated stream and requiring a room event to arrive before the stream closes. The tested reference configuration is documented in `docs/operations/nginx-php-fpm.md`.

## Presence leases

Each browser tab uses a distinct UUID and renews its lease every 20 seconds. `PRESENCE_LEASE_SECONDS` defaults to 45 and must remain greater than the browser renewal interval; supported values are 30-300 seconds. `INACTIVITY_WARNING_SECONDS` defaults to 60 and controls when the browser warns that a room's configured inactivity timeout is approaching.

Presence is distinct from room membership. Lease expiry, an unclean disconnect, or room inactivity removes the tab from the active-user list but does not remove the account's persistent room membership or room role.

## Administration, retention, and maintenance

User, audit, and system-status controls are visible only to Super-Administrators and Administrators. Room controls are visible to Super-Administrators, Administrators, Chat Admins, and owners of the selected room. Only Super-Administrators may change registration, administrative-MFA, or retention policy.

Sensitive actions additionally require active privileged step-up (a recent re-confirmation of the password, passkey or authenticator code), among them: every Super-Administrator setting (operational settings, application name, installation icon, sign-in decoration, accessibility feedback, lockdown, registration protection, authenticator key settings and policies), global role changes, administrator password resets, direct-message inspection and revision review, room deletion and restoration, and, for one's own account, password changes, MFA and recovery-key management, connecting or disconnecting a sign-in provider, signing out other sessions, personal-data export and account closure. The API documentation in [`docs/api/`](docs/api/) describes the individual routes.

Coarse role and feature-policy checks occur before step-up, so an unauthorized account is denied without receiving an authentication prompt. Successful verification and the later protected action create separate audit records.

Administrative-MFA enforcement covers `super_admin`, `admin`, `chat_admin`, and `global_moderator`. It cannot be enabled until every current holder has a second factor (a passkey or an authenticator app) and an unused recovery code. Once enabled, later protected-role grants require a second factor and are enforced both by the application transaction and PostgreSQL.

Room-message, direct-message, and audit retention default to `0`, meaning permanent retention. Nonzero policies become effective only when maintenance runs:

```sh
composer maintenance:dry-run
composer maintenance
```

The command also removes expired presence and SSE leases, old realtime events and throttle ledgers, signed-in session records retired more than seven days ago, expired username reservations, deleted attachment files, and opaque orphan files older than their grace period. `docs/operations/maintenance.md` lists every step and result field. Every invocation is recorded with mode, status, duration, and result or failure information. A destructive run with attachment-file failures is recorded as a warning and does not count as a fresh clean success.

The overdue state on `/admin-status.php` and in Prometheus metrics uses the maintenance maximum age: Operational settings › Health checks › **Maintenance maximum age, in hours** (`maintenance_max_age_hours`, 1–720). Until a value is saved there, `MAINTENANCE_MAX_AGE_HOURS` (default 26) applies, and **Use the server default** returns to it. Schedule maintenance as the same operating-system account that owns attachment storage. Ready-to-adapt files are provided for systemd (`deploy/systemd/`) and for cron with rc.d on NetBSD (`deploy/netbsd/crontab.example`, described in `docs/operations/netbsd-apache.md`). See `docs/operations/maintenance.md`.

Message revisions reference their canonical room or direct message with `ON DELETE CASCADE`. Soft deletion retains revisions; hard deletion by configured message retention removes the canonical message and revision chain together.

## Installation themes

An installation theme gives the web client your site's colours, type and shapes, and optionally a site header and a footer line that link back to your site. A Super-Administrator uploads it under Operational settings › Name and appearance › **Installation theme**, which shows the active theme, its colours, fonts and licences, and offers **Replace…**, **Download package** and **Remove theme**. Without a theme, every page uses ChitChat's built-in look, Lantern. Members can still choose one of the built-in schemes in Appearance, where the theme takes Lantern's place under its own name. The theme is stored in the database, so ordinary backups include it, and it is served from ChitChat's own origin. The native apps don't use it. The admin API is described in [`docs/api/installation-theme.md`](docs/api/installation-theme.md).

Uploading needs the PHP extensions `zip`, `intl` and `gd` with WebP, plus PHP upload limits of at least `upload_max_filesize = 4M` and `post_max_size = 5M`. Without them, the card says which one is missing and offers no upload. An active theme keeps working either way. What to check when pages show Lantern although a theme is active is in [`docs/operations/installation-theme.md`](docs/operations/installation-theme.md).

### The package

A theme package is a ZIP of at most 4 MB with `theme.json` at the top and its other files under `fonts/`, `images/` or `licenses/`, at most 16 entries in all (folder entries count too): WOFF2 fonts in `fonts/`, licence texts (`.txt`, UTF-8) in `fonts/` or `licenses/`, and the header mark (PNG or WebP) in `images/`. Every file must be named in `theme.json`. ChitChat checks the whole package and lists every problem it finds, each with its place in `theme.json` (for example `colors.dark.text`), so a refused package can be fixed in one pass. Nothing changes until a package passes.

`theme.json` needs `format` (always `1`), `name` (up to 40 characters), `version` (up to 20), `modes` and `colors`. Everything else is optional, and what a theme leaves out stays as in Lantern:

- `about`: a sentence about the theme, up to 300 characters, shown on the admin card.
- `modes`: `["dark"]`, `["light"]` or `["light", "dark"]`. A theme with one mode is always shown in it to people who use it, and Appearance tells them so.
- `colors`: one set per mode, each with the 24 colour roles of Lantern's `public/assets/css/tokens.css` written `#rrggbb` (`accent-stripe` is optional; without it there is no stripe). Every set must meet the contrast pairs in [`resources/design-contrast-pairs.json`](resources/design-contrast-pairs.json), the same list the built-in schemes are tested against.
- `fonts`: up to three fonts with up to six files between them. Each has an `id`, a `family` name, a `fallback` (`sans-serif`, `serif` or `monospace`), its `files` (a weight from 100 to 900 in steps of 100, or a `[min, max]` range for a variable font) and its `license`.
- `type`: which font and weight the roles `body`, `display` (headings), `control` (buttons) and `machine` (labels and times) use, with optional `case` (`none` or `uppercase`) and `tracking` (−0.05 to 0.2 em) for all but `body`. The font must have a file for the weight the role uses.
- `shape`: the radii `radius-1`, `radius-2`, `radius-field`, `radius-bubble`, `radius-sheet` and `radius-pill`, in rem from 0 to 2 (`radius-pill` may also be `"pill"`).
- `switches`: `presence_style` (`ring` or `lamp`), and `warm_glow`, `sign_in_illustration` and `panel_shadows` (`true` or `false`, all on by default).
- `header`: a site header above every page with your `mark` (PNG or WebP, 96–400 pixels tall, at most 1200 wide and six times as wide as tall, not animated), its `alt` text, the `href` it links to, and an optional `link` with a short `label`. An optional `frame` puts the mark and the link where your own site's header has them (see [Lining the header up with your site](#lining-the-header-up-with-your-site)).
- `footer`: a line in every page's footer: a `lead` and a `parent` link ("Part of Harbour Collective"), an optional `note`, and up to eight `links`, each with an optional `lang`.
- `sign_in`: an `eyebrow` line above the sign-in form.

Every address must be an absolute `https` address with a domain name. Text is checked for control, direction and invisible characters. ChitChat re-encodes the mark, checks every font file's WOFF2 structure, and stores only the values it understood.

A minimal theme sets only colours, here a dark-only one for the fictional Harbour Collective:

```json
{
  "format": 1,
  "name": "Harbour",
  "version": "2026.12.1",
  "modes": ["dark"],
  "colors": {
    "dark": {
      "ground": "#0b0d10", "surface": "#14171c", "raised": "#1c2027", "line": "#2a2f38",
      "field-line": "#6f7785", "text": "#d8dde5", "text-muted": "#99a2b0",
      "signature": "#8fb3d9", "on-signature": "#0a0f16", "signature-text": "#8fb3d9", "signature-hover": "#adc7e4",
      "outgoing": "#1c2836", "on-outgoing": "#d8dde5",
      "presence": "#4cc38a", "presence-text": "#8fb3d9", "presence-wash": "#1b2532",
      "live": "#4cc38a", "mention": "#8fb3d9", "mention-text": "#8fb3d9", "mention-wash": "#1b2532",
      "unsure-line": "#e3b341", "warning": "#e3b341", "error": "#e3b341", "steward": "#d8dde5"
    }
  }
}
```

Zip it with `theme.json` at the top, not inside a folder (for example `zip harbour.zip theme.json`), and upload it. **Download package** gives back the active theme as a package that uploads again unchanged, which is the easiest way to start a new version.

### Lining the header up with your site

Without a `frame`, the header's mark stands 16 to 24 pixels from the window's left edge and the link as far from the right one. If your own site keeps its logo in a centred column, the logo jumps sideways whenever someone moves between your site and ChitChat. `header.frame` (ChitChat 3.27.0 or newer) gives the header your site's measurements, all in whole CSS pixels:

- `width`: the width of your site's header column, its side padding included (640–2560).
- `padding`: that side padding (8–64). The mark starts this far inside the column and the link ends this far inside it.
- `top`: the space above the mark (8–24). ChitChat keeps the same space below it.
- `narrow`, optional: `max_width` (320–1024) and `mark_height` (32–48) for a smaller mark in windows up to that width. The mark is 48 pixels tall otherwise.

```json
"header": {
  "mark": "images/harbour-mark.png",
  "alt": "Harbour Collective",
  "href": "https://harbour.example/",
  "link": { "label": "Programme", "href": "https://harbour.example/programme/" },
  "frame": { "width": 1120, "padding": 24, "top": 12, "narrow": { "max_width": 600, "mark_height": 40 } }
}
```

The column is centred in the window less the room a scrollbar takes, on every page: also on those that never scroll, such as an open room, because that is where a page of your site has it. In a window narrower than the column, the mark and the link keep `padding` from the edges, though never more than 7.5% of the window's width, so a wide padding leaves the link its room on a phone.

The header is as tall as `top`, the mark, `top` again and its one-pixel line (73 pixels here, 65 in narrow windows). It is never lower than 57 pixels, which its links and their focus rings need, and it grows with a reader's larger text size. In both cases the mark sits in the middle, further from the top than `top`.

For the mark to stand still, your site's pages must keep a scrollbar's room too, with `scrollbar-gutter: stable` on `html` or pages that always scroll. In a browser that can't keep that room (Safari before 18.2, with scrollbars that are always shown), the mark stands half a scrollbar further right on pages that don't scroll.

### Font licences

Only package fonts whose licence allows serving them on a website. A theme serves its font files publicly, to everyone who opens ChitChat, signed in or not, and so ChitChat requires each font's licence text in the package and serves it next to the font; the admin card links to it. Fonts under the SIL Open Font License (OFL) allow this when you include their licence text. A commercial font usually needs a web licence of its own. Whether a font may be used is up to whoever uploads the theme; ChitChat checks only that a licence text is there.

## Operational status and metrics

The Administrator status page reports aggregate application, PostgreSQL, attachment-storage, realtime, security-ledger, and maintenance information. It does not display usernames, message bodies, attachment names, IP addresses, credentials, or bearer secrets.

Prometheus output is disabled while `METRICS_BEARER_TOKEN` is empty. To enable it, configure a random token containing at least 24 characters and send it as:

```text
Authorization: Bearer <token>
```

System status also shows phone alerts (the Web Push queue) and backups. Backups are tracked from `bin/chitchat-backup` runs and count as overdue after Operational settings › Health checks › **Backup maximum age, in hours** (`backup_max_age_hours`, 0–720, default 26). Set it a little above your backup interval. **On an instance without scheduled `chitchat-backup` runs**, such as a test or staging instance, or one backed up by host snapshots, set it to `0`: otherwise System status and `chitchat_backup_overdue` report backups overdue. See [`docs/operations/backup-restore.md`](docs/operations/backup-restore.md#backup-freshness-in-chitchat).

Protect `/metrics.php` with HTTPS and reverse-proxy or network restrictions in addition to the application bearer token. See `docs/operations/observability.md` for the metric list, scrape configuration, privacy boundary, and alert suggestions.

### Search engines

Operational settings › Rules and help › **Search engines** decides whether search engines may index the public pages: the sign-in page and the documents written here. Everything else always carries `X-Robots-Tag: noindex`. ChitChat serves `/robots.txt` and `/sitemap.xml` itself. A new installation starts kept out; an upgraded one starts "Not chosen yet", as before, until an administrator chooses. Letting search engines index the pages needs `APP_ORIGIN`. Remove any `robots.txt`, `sitemap.xml`, `Alias` or vhost-wide `X-Robots-Tag` on the web server, or it takes precedence over ChitChat's answer. See [`docs/operations/search-engines.md`](docs/operations/search-engines.md).

### Report counts for a sign-in provider

`OPERATOR_API_TOKEN` (at least 32 printable ASCII characters, no spaces) switches on `GET /api/v1/operator/report-counts.php`. A sign-in provider's account system can ask it how many different people reported one of its accounts in the last 24 hours and 7 days, with guests counted separately. It returns counts only, and dismissed reports still count. It's off while the token is empty. `OPERATOR_API_PROVIDER` is required with it: the configured sign-in provider (for example `networkxxiii`) whose accounts the token may ask about. Any other provider answers `404`. Send the token as `Authorization: Bearer <token>`. On Apache, the vhost needs `CGIPassAuth On`, or PHP never sees the header (see [`docs/operations/netbsd-apache.md`](docs/operations/netbsd-apache.md)). If you switch it on, mention in your privacy notice that this number is shared. See [`docs/api/operator-report-counts.md`](docs/api/operator-report-counts.md).

## Attachments

`ATTACHMENT_STORAGE_PATH` defaults to the repository's absolute `var/uploads` directory. A custom value must be an absolute path outside `public/`. Files are stored with random extensionless keys in two-level shard directories and are never addressed directly by the web server.

`ATTACHMENT_MAX_BYTES` defaults to 10 MiB and accepts values from 1 KiB through 100 MiB. PHP and the reverse proxy must permit at least the same request size. Set `upload_max_filesize` and `post_max_size` at or above the ChitChat limit, with `post_max_size` slightly larger for multipart overhead.

The allowlist is JPEG, PNG, GIF, WebP, PDF, plain text, CSV, JSON, and ZIP. SVG, HTML, scripts, executables, and unknown binary types are rejected. Only raster image formats may be served inline.

Moderator or author deletion immediately revokes downloads. Physical files remain until the configured deleted-attachment retention expires. Failed upload transactions may leave opaque files; maintenance removes them after the orphan grace period.

## Direct messages, revisions, and privacy

Direct messages are ordinary server-side PostgreSQL records. They are **not end-to-end encrypted**. Retention is permanent by default and may be changed by a Super-Administrator; the inbox reads the active policy from the server.

`DM_ADMIN_INSPECTION_ENABLED` defaults to `1`. Set it to `0` to disable administrative canonical-content access. `DM_ADMIN_INSPECTION_ROLE` defaults to `super_admin`; `admin` permits both Administrators and Super-Administrators. Chat Admins, Global Moderators and room owners never receive DM inspection through these settings.

Historical message revision review is independent from canonical DM inspection. `MESSAGE_REVISION_REVIEW_ENABLED` defaults to `0`; enabling it still requires `super_admin` unless `MESSAGE_REVISION_REVIEW_ROLE=admin` is explicitly configured. Every successful review requires recent step-up and a fresh reason, is limited to an exact message ID with retained revisions, and is audited without copying historical bodies into audit metadata. ChitChat does not automatically notify participants when review occurs.

A direct-message block in either direction prevents new text and attachment sends while preserving retained history. The public relationship response reveals whether the current user created a block and only a generic messaging-availability flag; it does not identify whether the other participant blocked the account.

Personal-data exports are machine-readable snapshots of retained data associated with the signed-in account. They require recent step-up, are rate-limited and audited, and deliberately exclude credentials, session state, attachment bytes and storage keys, incoming block identities, hidden revisions authored by other users, and audit entries belonging only to another actor.
