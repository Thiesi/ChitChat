# Changelog

All notable changes to the reconstructed ChitChat application are documented here.

The project uses semantic versioning. Release-candidate versions are pre-releases and may still require schema or configuration changes before a stable release.

## [Unreleased]

## [3.27.0] - 2026-12-27

An installation theme can line its header up with its own site's header; two layout fixes; and a security update for two libraries, neither reachable in ChitChat. No migrations, no configuration changes and no API changes. `vendor/` changes, so run `composer install`. See the [`v3.27.0` release notes](docs/releases/v3.27.0.md).

### Added

- An installation theme can line its header up with its own site's header, so the site's logo stands still when someone moves between the site and ChitChat. The optional `header.frame` in `theme.json` takes the width and side padding of the site's header column, the space above the mark, and optionally a smaller mark for narrow windows, all in whole CSS pixels. The mark and the link then sit in that centred column on every page, the chat included. See [INSTALL.md › Lining the header up with your site](INSTALL.md#lining-the-header-up-with-your-site). (#520)
  - The column is centred in the window less the room a scrollbar takes, also on pages that never scroll, so the mark doesn't move between a page with a scrollbar and one without. The header's ground and line still reach the window's edge.
  - Without `header.frame` nothing changes: a theme that is already uploaded keeps its header as it is, and so does an installation without a theme.
  - A package with `header.frame` needs this version: an older ChitChat refuses it as an unknown key. A theme's stylesheet address changes once (its generator version is now 3), so browsers fetch it again.

### Fixed

- With an installation theme, the bar on error pages ("There's nothing here" and the like) sat inside the page's padding: 24 pixels down and 16 in from each side, so the site's mark jumped there. It opens the page edge to edge now, as on every other page. (#520)
- The empty message box in Rooms and Direct was one pixel short of its one row until it was first clicked or typed in. Where scrollbars take room (most Windows browsers), that showed as a small scrollbar with arrows at the end of the box. The box was first fitted to its text while the page was still hidden, when there was nothing to measure; it now keeps its one row then, and is fitted again when it comes into view. (#522)

### Security

- `league/commonmark` 2.10.12 → 2.11.5 and `spomky-labs/pki-framework` 1.6.4 → 1.6.5, for two new advisories that made `composer audit` fail: GHSA-3jp3-hwvj-8g9p (a small Markdown document with many tables, or a long table of contents, could use up the memory limit) and GHSA-p4fv-3wh4-fgcj (a certificate chain with many names could take seconds to check). Neither is reachable in ChitChat: policy documents are rendered with CommonMark's core rules only, without the table and table-of-contents extensions, and nothing checks certificate chains (the certificate library is only a dependency of the JWT library that Web Push uses, and sending a push loads none of it; sign-in providers and passkeys use ChitChat's own checks, and passkeys accept only `none` attestation). `vendor/` changes, so an upgrade needs `composer install`. (#521)
  - `pki-framework` 1.6.5 adds one package, `symfony/polyfill-intl-normalizer`, which defines a `Normalizer` class on servers without the `intl` extension. Uploading an installation theme still needs the extension itself: the check now asks for `intl`, not for that class, so nothing changes on any server.
  - CommonMark 2.11 reads a few rare constructs differently, so a stored policy document (rules, privacy, legal notice or terms, in any language) that uses one may render differently: a line that starts with `<source>` or `<search>`, tabs between the parts of an inline link, emphasis next to some uncommon space characters, trailing form feeds, a hard break after `&#32;`, `\&copy;` in a link's address, and a reference title that ends in `\"`. Escaping and link filtering are unchanged.

## [3.26.0] - 2026-12-18

Typed names stay out of request addresses: five lookups also accept `POST` with a JSON body. No migrations and no configuration changes, the API changes are additive, and `vendor/` stays as in 3.25.2. See the [`v3.26.0` release notes](docs/releases/v3.26.0.md).

### Changed

- Typed names stay out of request addresses (#514, #515). The five lookups that take what someone typed also accept `POST` with their parameters in a JSON body: people search for direct messages (`direct-messages/users.php`), @-mention completion (`rooms/mentionable-users.php`), the user directory (`admin/users.php`), who can be invited to a room (`admin/rooms/search-users.php`) and direct-message inspection (`admin/direct-messages/users.php`). ChitChat's own pages now use that form, so a web server's access log no longer records what people type there. ChitChat itself never stored it.
  - `GET` with query parameters keeps working unchanged, for clients that are already installed.
  - `GET /api/v1/session.php` advertises the new form as `capabilities.lookups_by_post`.
  - The `POST` form needs the CSRF header, takes typed JSON values and ignores parameters in its address. Any other method gets `405` with `Allow: GET, POST`. See [`docs/api/lookups.md`](docs/api/lookups.md).
  - One malformed `GET` answers with a different message: `?search[]=…` on the two direct-message lookups is now refused as "search must be a string query parameter." It was a `400 validation_error` before, too.

## [3.25.2] - 2026-12-15

Two layout fixes. No migrations, no configuration changes and no API changes, and `vendor/` stays as in 3.25.1. See the [`v3.25.2` release notes](docs/releases/v3.25.2.md).

### Fixed

- With an installation theme, the bar at the top ended a scrollbar's width short of the window's right edge on short pages, in browsers whose scrollbars take room (since 3.25.1). It spans the window again, and its link stays in one place whether or not a page has a scrollbar. Centred pages still don't move sideways. Without a theme nothing changes
- On Activity with nothing new, the words and the button stood at the left and the drawing's orange dot at the card's edge, apart from the bubble they belong to. All of it is centred, as in Direct and Search

## [3.25.1] - 2026-12-15

A consistency pass over every screen. No new design: the pages now agree with each other about where things are. The Web Push and Markdown libraries are updated. No migrations, no configuration changes and no API changes; `vendor/` changes, so run `composer install`. See the [`v3.25.1` release notes](docs/releases/v3.25.1.md).

### Changed

- The navigation stays on screen from one page to the next. It used to disappear until the new page knew who was signed in, and on some pages came back below the window for a moment. The tab remembers what the navigation showed (guest or member, where Stewarding leads, the two unread counts; nothing about who is signed in), and signing out forgets it
- Page titles sit at one height on every page, and at one left edge wherever the page isn't a centred column. You's list is where the lists of Rooms and Direct are, and as wide. Search and the moderation queue have the same header as every other page instead of a card, and the Stewarding pages share one place for their navigation
- The footer is at the bottom of the window on every page with little on it. Rooms, You on phones and the "not published" page of a document have it too
- Direct matches Rooms: the same column for messages and message box, the same rows in the list, the same header height, and the same hint under the message box
- The small line above a document's title and on error pages is in sentence case, like every other page's

### Fixed

- Direct messages had an empty gap under each one, where Edit, Delete for everyone and Report waited out of sight. They are now in the message's floating toolbar, as in rooms, and the toolbar of a short incoming message no longer runs out of the conversation
- On touch phones the bottom bar was lower than the room kept for it, with its icons against its upper edge
- On phones the emoji picker ran off the left edge of the window
- In rooms, the exact time shown on someone else's message stretched across the whole bubble
- Direct offered "More actions" with no conversation chosen
- A page that couldn't open (such as a revision review that is switched off) was two windows tall, and Activity scrolled on phones with nothing more to show
- Operational settings drew two lines under its section links
- Centred pages no longer move sideways when a scrollbar comes or goes
- On phones, the moderation queue, DM inspection and Search have the same margins as other pages; DM inspection's fields and buttons no longer touch

### Dependencies

- `minishlink/web-push` 11.0.1, with `web-token/jwt-library` 4.3.1 and `brick/math` 1.0.0 (#501), and `league/commonmark` 2.10.12 (#502). For development only, `@playwright/test` 1.66.0 (#503)

## [3.25.0] - 2026-12-15

Search engines: an installation decides whether search engines may index its public pages (the sign-in page and the documents written in ChitChat), and ChitChat serves `robots.txt` and `sitemap.xml` for it. Existing installations start "not chosen", with their public pages as before; every other response now carries `X-Robots-Tag: noindex`. Indexing needs `APP_ORIGIN`, and where an instance should be indexed the web server must not serve its own `robots.txt` or set `X-Robots-Tag` vhost-wide. Origin settings written with a trailing slash are fixed. One forward-only migration (`0069`) and additive API changes. See the [`v3.25.0` release notes](docs/releases/v3.25.0.md).

### Added

- Search engines (#504): Operational settings › Rules and help › **Search engines** decides whether search engines may index the public pages: the front page, and the rules, terms, privacy policy and legal notice while they're written here. ChitChat now serves `/robots.txt` (an allow-list with a `Sitemap` line when indexing; all crawling allowed when kept out, so the `noindex` is seen) and `/sitemap.xml` (only when indexing). An optional list of up to 10 additional public pages, which the web server serves at the same address, goes into the sitemap (ChitChat can't mark them `noindex`). New installations start kept out; existing ones start "not chosen", with their public pages as before, until an administrator chooses. Indexing needs `APP_ORIGIN`. Migration `0069`. See `docs/operations/search-engines.md`

### Changed

- Every PHP response now carries `X-Robots-Tag: noindex`, except the front page and the hosted policy pages, at their exact address, while the installation lets search engines index them, or hasn't chosen yet (#504). Those pages gain a canonical link on `APP_ORIGIN` and a meta description; the front page's is the sign-in description when there is one

### Fixed

- An origin setting written with a trailing slash (`APP_ORIGIN=https://chat.example.org/`, and the same for `WEBAUTHN_ORIGIN` and `OIDC_REDIRECT_ORIGIN`) kept the slash, which gave `//` in addresses built from it, such as the app sign-in's browser address. It could also make `APP_ORIGIN` and `OIDC_REDIRECT_ORIGIN` differ, which switched the app sign-in off. The slash is now dropped when the setting is read (#506)

### Documentation

- `docs/roadmap.md` describes sign-in through OpenID Connect providers as shipped work instead of deferred, and drops statements that had gone stale (#508)

## [3.24.0] - 2026-12-14

Uploads can require a trusted account: the operational setting **Uploads need trust** ships **off**, so nothing changes until an administrator switches it on. A sign-in provider's account system can end an account's sign-ins and remove its upload trust (`bin/chitchat-revoke`), and can read report counts through an optional operator API (`OPERATOR_API_TOKEN` with `OPERATOR_API_PROVIDER`; on Apache it needs `CGIPassAuth On`). One forward-only migration (`0068`) and additive API changes. A second-factor step pending during the upgrade has to start again once. See the [`v3.24.0` release notes](docs/releases/v3.24.0.md).

### Added

- Uploads can require a trusted account (#496). The operational setting **Uploads need trust** (`uploads_need_trust`) is **off by default**: nothing changes until an administrator switches it on. While it's on, room and direct-message attachments and uploading a profile picture answer `403 upload_trust_required` for an untrusted account; taking over the Google or Twitch picture stays open to everyone. Trust comes from a steward (`POST /api/v1/moderation/upload-trust.php`, Manage under People) or from the NETWORK XXIII central login's `chitchat-uploads` grant, synced at every sign-in and step-up. Super-Administrators always may upload. Switching the setting on keeps everyone with an account at that moment able to upload (provider-linked accounts through provider trust, unless the central login has already said they lack the grant); accounts created while it's on start untrusted; switching it off changes no trust. Stewards follow the same rank rule as kicks and bans. `session.php` gains `uploads_allowed`, and the realtime event `uploads_allowed_changed` says when to re-read it. Migration `0068`
- `bin/chitchat-revoke <sub> chitchat|chitchat-uploads` for the central login's account tool (#496): `chitchat` ends every current sign-in of the account, with its push subscriptions (holders are asked to sign in again, not told about another device), and any second-factor step or app sign-in already in flight; it blocks nothing, so a sign-in that starts afterwards works once the central login allows it; `chitchat-uploads` removes the upload trust it gave. Exit 0/2/1 as for the forget hook. Call both hooks with a clean environment per instance
- `GET /api/v1/operator/report-counts.php` (#497): a sign-in provider's account system can read how many different people reported one of its accounts in the last 24 hours and 7 days, as counts only. Dismissed reports still count. Guest reporters are counted separately (`guest_reporters`). It's off unless `OPERATOR_API_TOKEN` (at least 32 printable ASCII characters) is set, together with `OPERATOR_API_PROVIDER`, the one configured sign-in provider it answers for; any other provider answers 404. It accepts the token only as `Authorization: Bearer`. On Apache this needs `CGIPassAuth On` in the vhost's `<Directory>` block, which the example now has. Rate-limited by IP (`operator_report_counts`, 600 per 600 s, failed attempts included). It starts no session. See `docs/api/operator-report-counts.md`

### Changed

- The Google or Twitch profile picture is now saved by `POST /api/v1/account/avatar/import-save.php`, which crops the server's own copy to `{x, y, size}`, once (#496). `account/avatar/imported.php` only shows it now. Before, the browser uploaded the cropped result through `account/avatar/upload.php`

### Documentation

- `docs/api/upload-trust.md` (new): the setting, the trust states when switching on, off and on again, the steward and provider rules, `uploads_allowed`, the event and `bin/chitchat-revoke`. Session, realtime, attachments, account, operational settings, admin and `INSTALL.md` point to it

## [3.23.0] - 2026-12-09

Sign-ins unused for `SESSION_IDLE_DAYS` days end in ChitChat's own sign-in registry: they leave "Signed-in sessions", stop receiving push, and maintenance retires them with their push registrations. One forward-only migration (`0067`), no API changes, and nobody is signed out by the upgrade. On an existing installation the first sweep needs a one-time confirmation. See the [`v3.23.0` release notes](docs/releases/v3.23.0.md).

### Fixed

- "Signed-in sessions" listed sign-ins that had already ended, and their devices kept receiving push (#489, #493). Each sign-in now carries its own expiry (last use + `SESSION_IDLE_DAYS` + five minutes' grace), which requests, the list and push delivery enforce whether or not PHP has deleted its session. Its holder gets `401 authentication_required`, never `session_revoked`. Maintenance retires it and deletes its push subscriptions; a changed setting applies at the next use or maintenance run. The registry records why each sign-in ended

### Added

- `bin/maintenance-cleanup --confirm-idle-login-sweep`: the one-time, audited confirmation of the idle sweep on installations that existed before `v3.23.0`. Until then maintenance only reports `idle_login_sessions` and `idle_login_push_subscriptions`. A new installation starts confirmed

### Documentation

- `docs/operations/maintenance.md` gains "Idle sign-ins": the confirmation, dry-run first, and that cron must see the web pool's `SESSION_IDLE_DAYS`. `docs/api/signed-in-sessions.md`, `docs/api/web-push.md` and `INSTALL.md` (PHP sessions) describe the registry's rule. Known follow-up: #491

## [3.22.2] - 2026-12-09

Members stay signed in: a sign-in ends after `SESSION_IDLE_DAYS` days unused (default 30), not after PHP's accidental 24 minutes. No database migrations, no API changes, one new optional setting, and nobody is signed out. See the [`v3.22.2` release notes](docs/releases/v3.22.2.md).

### Fixed

- Members, and ChitChat for Android, were signed out after about 24 minutes without a request (#488, #490): ChitChat never set `session.gc_maxlifetime`, so php.ini's 1440-second default applied. ChitChat now sets it before every session starts. Any API request with the sign-in's cookie counts as use. Guests keep their own shorter limits

### Added

- `SESSION_IDLE_DAYS` (optional, default 30, accepted 1-365). If the host pins another `session.gc_maxlifetime` (for example with `php_admin_value`), ChitChat logs one line per request naming both values. `INSTALL.md` gains "PHP sessions": pinned pool values, external session cleaners, shared session directories, and monitors (use `/health.php` or `/ready.php`)

### Documentation

- `docs/api/signed-in-sessions.md` states the idle rule instead of "no member idle timeout". Known follow-ups: #489 (retire ended sign-ins from the list, with their push registrations) and #491 (no session for cookieless requests that don't need one)

## [3.22.1] - 2026-12-08

The page footer on phones, and the installation theme card's wording. No database migrations, no configuration or API changes, and nobody is signed out. See the [`v3.22.1` release notes](docs/releases/v3.22.1.md).

### Fixed

- The page footer on phones (#485, #486): a line breaks only between items, a "·" stays with the item before it and never starts a line, and "Powered by ChitChat" stays in one piece with its mark. Narrower than 48rem, ChitChat's own footer takes three lines (documents, accessibility link, attribution) without a trailing "·". Wider screens are unchanged
- The installation theme card (#462, #484, #486): removing a stored theme this server can't read says that everyone already sees Lantern, and afterwards "Stored theme removed."; its two notes share one style

### Internal

- The unused CSS rule for a footer inside a popover is removed (from #106). The theme card's tests use the validator's real problem wording. A whitespace-only tidy-up in `src/View/ThemeChrome.php`

## [3.22.0] - 2026-12-08

The installation theme card: a Super-Administrator sees, uploads, replaces, downloads and removes the installation theme in Operational settings, and the theme takes the built-in look's place in Appearance. Without a theme nothing changes. No database migrations, no configuration changes, additive API changes, and nobody is signed out. See the [`v3.22.0` release notes](docs/releases/v3.22.0.md).

### Added

- The installation theme card (#462, #480) in Operational settings › Name and appearance: the active theme with its colours, fonts and licences, **Replace…**, **Download package** and **Remove theme**, every problem of a refused package listed above the button that was used, and why uploading isn't available when this server can't take one. In Appearance the theme takes the built-in look's place under its own name, and a one-mode theme says so in place of the mode choice. `get.php` adds `upload_policy`, and the theme description's `header` adds `mark_url`
- Operator documentation for installation themes (#480, #481): how to build a package in INSTALL.md, and requirements, backups and troubleshooting in `docs/operations/installation-theme.md`

### Fixed

- A stored theme that can't be read on this server no longer leaves the card unable to load (#482): `get.php` answers `stored_theme_unreadable: true`, and the card offers **Remove theme** and the upload. Uploading the same package again now writes it afresh, which repairs a damaged stored copy

## [3.21.0] - 2026-12-08

Installation themes: a Super-Administrator can give the installation its own look by uploading a validated theme package through the admin API. The admin card follows in a later release. Without a theme nothing changes. One forward-only database migration (`0066`), no configuration changes, additive API changes, and nobody is signed out. See the [`v3.21.0` release notes](docs/releases/v3.21.0.md).

### Added

- Installation themes (#462, #478): a theme package (colours for one or both modes, type, shape, fonts with their licences, a parent-site header mark, footer line and sign-in eyebrow) is validated, stored in the database and served from ChitChat's own origin. The stylesheet holds only typed values, never text from the package. Upload, removal and download are Super-Administrator actions with step-up, audit and their own rate limit, under `admin/settings/theme/`. Members who chose another built-in scheme keep it, and a dark- or light-only theme sets its mode only while it is the member's look. Upload needs the optional PHP extensions `zip`, `intl` and GD with WebP; serving needs none of them.

## [3.20.2] - 2026-12-07

An accessibility fix: in High contrast light, the "@" mention badge and Activity's mention icon read at 13.2:1 instead of 2.41:1. More groundwork for installation themes, with no visible change. No database migrations, no configuration or API changes, and nobody is signed out. See the [`v3.20.2` release notes](docs/releases/v3.20.2.md).

### Fixed

- High contrast light: the room list's "@" mention badge and Activity's mention icon drew dark ink on a dark brown mention colour (2.41:1). The mention colour there is now High contrast dark's yellow (13.2:1 under the ink), and both marks get a thin text-coloured border for their shape. No other scheme changes (#474, #476).

### Internal

- Installation themes, continued, with no visible change: the theme chrome (parent-site bar, footer line, sign-in eyebrow and accent stripe) renders nothing without a theme (#462, #473); the theme package validator, independently security-reviewed and not yet called; and the contrast pairs every scheme is tested against, now one shared list that themes will be held to as well (#462, #475).
- CI runs each browser suite in four parallel shards (#469, #470).

## [3.20.1] - 2026-12-07

A security update for the certificate library `spomky-labs/pki-framework`, and presentation switches that prepare installation themes with no visible change. No database migrations, no configuration or API changes, and nobody is signed out. See the [`v3.20.1` release notes](docs/releases/v3.20.1.md).

### Security

- `spomky-labs/pki-framework` 1.6.3 → 1.6.4, a patch-level update for twelve new advisories that made `composer audit` fail: GHSA-q69f-pmfg-rrcf, GHSA-6g3r-wqc4-gmgg, GHSA-73xv-r2ch-g9rg, GHSA-rrcw-wmw5-fhhf, GHSA-8455-6cc5-5q3x (denial of service), GHSA-xmjr-hx87-4x33, GHSA-7mch-3x43-w5pp, GHSA-2jpc-5g88-6926, GHSA-cw43-4q57-3pf3 (certificate validation bypasses), GHSA-cj2p-wqcw-66qf, GHSA-rh7f-69vc-w2m3 (malleable or misread encodings) and GHSA-ffhw-jhcg-cg73 (an uncaught `TypeError`). None is reachable in ChitChat: the library comes in only through the Web Push library, whose VAPID signing and payload encryption build their keys by hand for OpenSSL. ChitChat passes its VAPID keys as raw keys, and nothing in ChitChat parses certificates, PEM or ASN.1 from outside (#471).

### Internal

- Pages can carry an installation theme's presentation switches (presence lamp, warm glow, sign-in illustration, panel shadows), and the display, control and machine type roles apply to their elements. Without a theme nothing changes, and every visual baseline is unchanged (#462, #467).

## [3.20.0] - 2026-12-07

Operational settings in two columns, with section links that stay in view, iOS home-screen icons that follow the installation icon, and design tokens that prepare installation themes with no visible change. No database migrations, no configuration or API changes, and nobody is signed out. See the [`v3.20.0` release notes](docs/releases/v3.20.0.md).

### Changed

- Operational settings is laid out in two equal columns on wide screens, with the cards grouped by meaning and both columns ending level; Rules and legal documents and Accessibility feedback span both, with the four documents in a two-by-two grid. Each section opens with a one-line description. On phones the cards are one column in Tab order. From 48rem the section links stay at the top while scrolling and mark the section in view, and a field reached with Tab or a section reached by its link comes out below them. Saves, confirmations, step-up and errors are unchanged (#460, #461).

### Fixed

- `/apple-touch-icon.png` and `/apple-touch-icon-precomposed.png`, which iOS requests on its own, are answered by ChitChat like `/favicon.ico`: the installation icon's 180 px rendition, or the packaged Lantern icon without one, before any session and with `no-cache`, an ETag and `304`. The 404 and error pages link the apple-touch icon. Hosts that map those paths to static files should remove the mapping (#463, #464).

### Internal

- Corner radii, font stacks, elevation shadows and presence glows are design tokens in `tokens.css` with Lantern's existing values, and "live" and "mention" are their own colour slots, defaulting to presence. Every visual baseline is unchanged; a test refuses literal radii and font stacks outside `tokens.css`. This prepares installation themes (#462, #465).

## [3.19.0] - 2026-12-06

Navigation between the Stewarding pages, decided by the same rules as the pages themselves, and Operational settings in four sections, with Access saved on its own. No database migrations, no configuration changes, an additive API field, and nobody is signed out. See the [`v3.19.0` release notes](docs/releases/v3.19.0.md).

### Added

- A Stewarding bar on all six Stewarding pages (Administration, Moderation queue, DM inspection, Revision review, System status, Operational settings). It shows only the pages the member may use, marks the current one, and appears once there are two or more. It replaces admin.php's header links, so the Moderation queue link, like the others, now appears only for members the queue lets in. API: `session.php` adds `stewarding`, six booleans saying which of those pages the signed-in member may use, `null` for guests and signed-out visitors (#456, #457).

### Changed

- Who may use which Stewarding page is now decided in one place (`StewardAccess`), which the services and endpoints call; the room-based parts mirror the queue's and the room lists' own checks, and tests pin them. Every API outcome, status and error code is unchanged. The rail's Stewarding entry and the System status and Operational settings page guards follow `stewarding` (#456, #457).
- Operational settings is in four sections, Access, Name and appearance, Rules and help, and Data and maintenance, with links to each at the top. Cards are as wide as their content needs and share rows on wide screens. Access (registration, guest access, ChitChat for Android and the MFA requirement) now saves on its own with "Save access"; the data cards save with "Save data and maintenance". Each save changes only its own settings, keeps the other form's unsaved edits, and asks only about its own consequences. The endpoint, step-up and audit entry are unchanged (#456, #458).

### Fixed

- The owner or a moderator of a room that has since been deleted now sees the Stewarding entry. The queue already let them in, and admin.php is where an owner restores the room (#456, #457).

## [3.18.0] - 2026-12-04

Sign in with the NETWORK XXIII central login (off until configured), one step-up rule for the web and the native app, a security update for `web-token/jwt-library`, and room and conversation rows that read in the order they appear. One forward-only migration (`0065`), so back up before upgrading. Two new optional settings for the new provider, additive API changes only, and nobody is signed out. See the [`v3.18.0` release notes](docs/releases/v3.18.0.md).

### Security and privacy

- `web-token/jwt-library` 4.2.10, a patch-level update for GHSA-9wrh-rc32-f9pr and GHSA-47cp-rxmj-fwr5, which made `composer audit` fail. Neither is reachable from outside in ChitChat: the library comes in only through the Web Push library, to sign the server's own VAPID tokens, and ChitChat processes no JOSE input with it (#455).
- Confirming a sensitive action through a sign-in provider follows one rule on the web and in the native app (#445):
  - The NETWORK XXIII central login must report when it asked again (`auth_time`).
  - Neither Google's nor Twitch's discovery document lists such a claim, so they may report none. Confirming through Google then proves a current Google session for the connected account, not a fresh sign-in. The docs now say so, and recommend a passkey for confirmations that need a fresh sign-in.
  - A reported `auth_time` must be an integer from the start of the attempt (minus 60 s) to now (plus 60 s). Before, the web had no upper bound, the native app accepted a malformed one from Twitch, and the native app refused every Google step-up.

### Added

- Sign in with the NETWORK XXIII central login, a third fixed OpenID Connect provider (`networkxxiii`, "Continue with NETWORK XXIII", with its red 23). It's off until `NETWORKXXIII_OIDC_CLIENT_ID` and `_SECRET` are set, requests only `openid`, and lets in only accounts whose `nx_services` claim lists `chitchat`: anyone else is refused on every round trip and audited as `auth.oidc_service_denied`. A step-up through it must carry a fresh `auth_time`. The central login's account tool calls `bin/chitchat-oidc-forget networkxxiii <sub>` when it deletes an account: it disconnects the identity and ends that account's ChitChat sessions, keeps the account, and is safe to repeat. Sign-in buttons now come in the order NETWORK XXIII, Google, Twitch. Migration `0065` allows the new provider name. API: `sign_in_providers` may list `{"id":"networkxxiii","label":"NETWORK XXIII"}` first, and `account/identities/list.php` adds `picture_import` to each provider (#441).

### Fixed

- Room and conversation rows give screen readers their parts in the order they appear: a room's name, who's here, then the badges left to right; a direct message's person, their state, then unread. The parts are separated by spaces. Nothing moves on screen (#439, #450).

### Internal

- `@axe-core/playwright` 4.14.1. Its Label in Name check runs on every surface except room and conversation rows, whose names start with the visible name; #449 asks whether they should change (#439, #450).
- The accessibility-feedback spec's two dark-theme tests run dark in Firefox too (#447, #448).
- Library updates: `league/commonmark` 2.10.10 (#437) and `nyholm/psr7` 1.8.3 (#438), whose security fixes don't reach ChitChat (see the release notes), and PHPStan 2.3.7 (#416).

## [3.17.0] - 2026-12-04

An installation can present itself in its own words: hosted legal notice and terms of service, document languages and translations, a sign-in description, and hiding "on ChitChat". Two forward-only migrations (`0063`, `0064`), so back up before upgrading. No configuration changes, additive API changes only, and nobody is signed out. Until the new settings are filled in, nothing visible changes apart from two small fixes. See the [`v3.17.0` release notes](docs/releases/v3.17.0.md).

### Added

- An installation can host its own legal notice and terms of service, not only link to them. Operational settings → "Rules and legal documents" has a form for each of the four documents. Hosted pages are `/legal-notice.php` and `/terms.php`, and "Terms" joins the footer between the community rules and privacy. When terms are published, registration and the guest note name them with the community rules. Terms have no version and no acceptance record of their own. Each hosted document has a language (English or German) and an optional translation in the other language, and every part of the page carries its own `lang`. Migration `0063`. With nothing configured, nothing changes. API: discovery has a new `terms` (`null` by default), and `show.php` accepts `terms` and `legal_notice` and adds `lang` and `translation` (#429).
- A Super-Administrator can give the sign-in page a short description of the installation (Operational settings → Sign-in description): plain text, up to 1000 characters, in English or German. It is rendered by the server after the sign-in form, so it is in the first HTML, and session.php publishes it as `sign_in_description` and `sign_in_description_lang`. The same Super-Administrator can hide the lockup's "on ChitChat" line under a renamed installation's name (Operational settings → Application name). Migration `0064`. With nothing set, nothing changes (#429).

### Fixed

- Registration with a privacy policy but no community rules showed the privacy link twice, in the links line and in its own sentence. It now shows once, and without rules the empty links line no longer leaves a blank row above the sentence (#429).
- The accessibility link's underline stops at its words instead of running into the gap before "(opens GitHub)" (#426).

### Internal

- The ChitChat for Android spec loads its dark-theme pages in the dark scheme instead of switching a loaded page, which slow WebKit runners sometimes measured in the light colours (#432, #434).
- The Operational settings baseline is refreshed after #440 and #435, and the admin settings spec now shows the sign-in description card and the "on ChitChat" checkbox, so axe and the 320 reflow check cover them in every engine (#442).

## [3.16.0] - 2026-11-29

A security update for two cryptography libraries, the prepared ChitChat for Android promotion (off), and sign-in pages that reflow at 200% text. One forward-only migration (`0062`), so back up before upgrading. No configuration changes, additive API changes only, and nobody is signed out. See the [`v3.16.0` release notes](docs/releases/v3.16.0.md).

### Security

- `spomky-labs/pki-framework` 1.6.3 and `web-token/jwt-library` 4.1.11, patch-level updates for new advisories that made `composer audit` fail. Neither library is reachable from outside in ChitChat's configuration: both come in only through the Web Push library to sign the server's own VAPID tokens, and passkeys use neither (#427).

### Added

- Pointing members to ChitChat for Android: a Super-Administrator setting (Operational settings → Access), "Also on Android" on the sign-in page and a "ChitChat for Android" row under You. Off by default, and it can't be switched on until a release knows the app's Google Play listing; migration `0062` adds `system_settings.android_app_promotion` (#417, #420, #421).

### Fixed

- At 200% text the sign-in, choose-username, restore-account and step-up pages reflow: their width steps follow the text size (#422, #425).

### Internal

- The TOTP setup-expiry browser tests control the page's clock instead of racing a real 800 ms expiry (#423, #424).
- A dead CSS rule that once hid the header's lantern at 24rem and below is gone (#419).

### For app developers

- Additive: `session.php` has an optional `android_app` key (`null` in this release); system settings has an optional `android_app_promotion` and a read-only `android_app_available`, and switching the setting on while unavailable is rejected with `409 android_app_unavailable`.

## [3.15.1] - 2026-11-19

A bug-fix update with no database migration, configuration change or API change; nobody is signed out. See the [`v3.15.1` release notes](docs/releases/v3.15.1.md).

### Fixed

- The room lantern's presence halo is no longer cut square on the narrow conversation header, which large default text also brings to desktop windows (#414).

### Operator notes

- The Nginx and Apache guides recommend `Cache-Control: no-cache` for `/assets/css/` and `/assets/js/`, so browsers revalidate stylesheets and scripts instead of reusing old ones for hours after an upgrade; CI's Nginx server sends it and checks it (#411, #413).

## [3.15.0] - 2026-11-19

Lantern Next, the web client's visual overhaul (L0 to L10), and five fixes. No database migrations, no configuration changes, no API changes, and nobody is signed out. See the [`v3.15.0` release notes](docs/releases/v3.15.0.md).

- Lantern Next (#381): deeper light paper and a conversation "stage" (#383); one button family, one focus ring on fields, one badge size, one avatar, room initials (#385); a quiet icon-only rail, the installation name heading every list, one page header (#390); one lit selected row, sentence-case labels (#391); a run's time shown once with every message's exact time kept, actions that take no room until hovered or focused, a slimmer composer, arriving messages rising into place, the empty room (#392); the sign-in hero, a segmented Sign in / Register, one main button on the second step, the one-colour mark in "on ChitChat" and "Powered by ChitChat" (#395, #227); one "More actions" menu in Direct, Activity notices as rows, a quiet search bar (#396); You's sections and scheme chips with a tick (#398); quiet cards and rows on the stewardship pages (#400); toasts at the bottom, settling dialogs and rising sheets, reduced motion on every page (#403); the other empty places, the status pages, a page-to-page cross-fade (#406); `docs/design/lantern-next.md` as the handoff for ChitChat Mobile (#407).

- A late send or upload no longer pulls keyboard focus back to the message box, in Rooms and Direct (#322, #408).

- Choosing a room again supersedes a load still in flight, so the room is drawn once (#402, #405).

- Resizing no longer refetches the session; the Register tab asks again only on signing in or out (#367, #409).

- Forced colours: the ordinary unread counts keep a border, and the current tab and unread badges are tested and claimed (#378, #380).

- The accessibility feedback hint wraps as one piece on phones (#377, #379).

## [3.14.0] - 2026-11-14

Privacy fixes for direct messages and room links, a configurable "Report an accessibility problem" link, polite screen-reader notices, clear notices for gone rooms and files, lock-manager waits on System status, and web polish. One forward-only migration (`0061`), so back up before upgrading. **Contract change** for callers outside a direct message (two error codes), plus additive API changes. No configuration changes, and nobody is signed out. See the [`v3.14.0` release notes](docs/releases/v3.14.0.md).

- **Contract change, DM privacy (#356, #359; #360, #362):** for a caller who isn't a participant, downloading a deleted DM attachment answers `404 attachment_not_found` (was `410 attachment_deleted`), and DM edit and delete answer `404 message_not_found` for every ID (were `403 message_author_required` and `409 message_already_deleted`). Participants are unchanged.

- Message and ping links no longer join a guest silently (nor do the new bare `/?room_id=N` links, which now open that room); gone rooms and files say so at once, as neutral notices (#334, #354, #363, #366).

- `HEAD` on both attachment download endpoints, with GET's status and headers, no body, and no file opened; `Allow` on every 405; only an exact-case `HEAD` is body-less (any other case is treated as GET) (#357, #361, #364).

- "Report an accessibility problem" (#219, #368, #371, #374): migration `0061` adds `system_settings.accessibility_feedback_enabled` and `accessibility_feedback_url` (`https://` or `mailto:` only); `GET`/`POST /api/v1/admin/settings/accessibility-feedback/…` (Super-Administrator, step-up for updates); public `session.php` `accessibility_feedback` (`{url}` resolved, or `null` when off); a link in the sign-in screens' footer and under You, with a destination hint; the accessibility statement claims only what's tested and lists the gaps.

- Polite toast region; only error toasts interrupt, as alerts (#369, #372).

- Lock-manager waits: `database.lock_manager_waits` and `_scope` in system status, `chitchat_database_lock_manager_waits` in `/metrics.php`, and a neutral row on System status (#365, #373).

- Room "@" badge from `unread_mention_count`, kept live and cleared on read (#355).

- Web polish from CCM's reads: a one-row composer that grows to `min(10rem, 35dvh)` (Direct `12rem`) with one focus ring and no grip, Direct's composer stacking like Rooms' below 320 CSS px, the hint hidden on touch, two-line room titles on phones, sender chits clear of the bubbles, the sign-in illustration hidden on narrow screens, and `tests/js/css-structure.test.js` (#351, #352, #256, #358, #366).

- Footer: "Powered by ChitChat" without the exclamation mark (#370).

## [3.13.0] - 2026-11-14

The web client's S7 redesign sweep (#173): no browser pop-ups, leaving a room from the web, a quieter connection status, error and not-found pages, empty screens with a next step, bottom sheets and large-text layouts on phones, and Activity notices first. No database migrations, no configuration changes, no API changes, and nobody is signed out. **Unknown paths that the web server falls back to `index.php` now answer `404` instead of the chat page with `200`:** point health probes at `/health.php` or `/ready.php`. See the [`v3.13.0` release notes](docs/releases/v3.13.0.md).

- Replace every browser pop-up (#341): edit messages inline in the bubble, delete in a styled confirmation with Cancel first, rename passkeys in a form dialog; `tests/js/no-native-dialogs.test.js` guards against new ones.

- Leave a room from the foot of the Members panel (#299, #342), with a private-room warning and the next room opened without a reload; the owner is told to transfer ownership first, including on a `409` race.

- Connection status on Rooms and Direct (#309, #343): a quiet "Live" that isn't announced, "Reconnecting…" after 3 s down, "Offline. You can't send until you're back." when offline; offline sends fail with "You're offline. Your message wasn't sent." and keep the draft. The line is no longer a live region; screen readers hear "Still reconnecting. New messages will appear once the connection is back." once, at the 30 s backoff cap, and "Connected again." on recovery.

- Error and not-found pages (#344, #345, #348): `public/index.php` answers paths other than `/`, `/index.php` and `/favicon.ico` with a `404` status page (no session started, security headers sent, `no-store`, `noindex`); uncaught page failures and true fatals render a `500` status page with the configured name, after discarding buffered output and stale headers, with 8 MiB extra memory after a fatal (never unlimited). APIs, the CLI and `APP_DEBUG` are unchanged. New `public/not-found.php`; optional Nginx `error_page` documented.

- Empty states with a next step everywhere, and the search privacy notice as one line with Learn more (#346).

- Phones (#347, #349, #350): bottom sheets below 768 px, with pinned actions on confirmation and form sheets; layouts hold down to 180 CSS px (composer, mention banner, bottom navigation, room header, headings), guarded by reflow and axe tests at 180 and 320 px; Activity notices first; one search scope control on narrow screens; muted page eyebrows; read notices in regular weight. Escape in a dialog from the phone Members sheet no longer closes the sheet.

## [3.12.0] - 2026-11-13

A web-client release: phone alerts and backups on System status, a Health checks card in Operational settings, search in the current room, a clearer navigation rail heading, and "wasn't sent" notices. No database migrations, no configuration changes, no API changes, and nobody is signed out. Instances without scheduled `bin/chitchat-backup` runs should set Backup maximum age to 0. See the [`v3.12.0` release notes](docs/releases/v3.12.0.md).

- Show phone alerts (the Web Push queue) and backups on System status, and add Operational settings › Health checks with Backup maximum age (0–720, 0 = off) and Maintenance maximum age (1–720, sent only when changed; "Use the server default" saves `null`) (#310, #312, #336).

- Search one room from the room header on wider screens (#318, #339): an "In # Room ✕" chip sends `room_id`, ✕ searches everywhere, and a gone or hidden room drops the chip with "This room isn't available any more." Highlights follow the server's `excerpt_matches`, falling back to word matching.

- Separate the rail's icon and name from the buttons with a hairline and a default pointer, and say "Your message wasn't sent." / "Your file wasn't sent." when a send or upload fails, matching CCM (#338).

- Document the Health checks fields for operators and link the settled-resume client contract (#337).

- Hash passwords in one place, unchanged in production (`PASSWORD_DEFAULT`, PHP's default options); only the test suite lowers the cost (#335). Run PHP lint in parallel (`composer lint` → `bin/lint`) and clean the test database with `DELETE` instead of `TRUNCATE` (#332).

## [3.11.0] - 2026-11-13

A privacy release: room routes no longer reveal private rooms (a contract change for one caller group), clear "no longer available" messages in the web client, and the right notice for guests whose visit ended. No database migrations, no configuration changes, and nobody is signed out. See the [`v3.11.0` release notes](docs/releases/v3.11.0.md).

- Say plainly when a room, message or file is no longer available (#326 client, #331): one sentence each, matching CCM, on send, join, reactions, uploads, edit and delete, and reports, and for links to a room or message that can't be found.

- Tell guests whose visit was ended "Your guest visit has ended." instead of "signed out from another device", whichever order the 401 and `forced_logout` arrive in (#328). Other stored sign-out reasons are kept.

- **Contract change:** room routes no longer confirm that a private room exists (#326). For a private room the caller isn't a member of, isn't invited to and can't moderate globally, every room route now answers exactly like a missing room: `404 room_not_found` instead of `403 room_forbidden`, `membership_required`, `invitation_required`, `presence_membership_required`, `forbidden`, or `409 not_a_member` from `leave`. Routes addressed by a message ID answer `404 message_not_found` , and attachment downloads `404 attachment_not_found`, also instead of `410 attachment_deleted`. Restoring a deleted room answers non-managers like a missing deleted room (`404`, instead of `403 forbidden` or a different message), and lifting a mute in a hidden or deleted room answers `404 mute_not_found`. Callers who can see the room (members, invitees, global moderators), and every public or unlisted room, are unchanged. For every caller, a message in a deleted room (or, for a guest, in a room closed to guests) now answers `message_not_found` and a mute in a deleted room `mute_not_found`, instead of `room_not_found`; the status stays 404. See [Room visibility in errors](docs/api/rooms.md#room-visibility-in-errors-326). No migration.

## [3.10.0] - 2026-11-13

Reliable live updates (settled resume, recovery after an upgrade or Back), room ownership transfer in the web client, the stewardship pages and the rest of You redesigned (Lantern S5b and S6), push and backup health in the System status API and metrics, and search in one room (API). Additive to API v1, with two forward-only database migrations (`0059` and `0060`) and no configuration changes. Nobody is signed out. After upgrading, the System status API reports backups as unknown (and overdue) until `bin/chitchat-backup` next runs; the status card and settings fields for push, backups and the max ages follow in a later release. See the [`v3.10.0` release notes](docs/releases/v3.10.0.md).

- Redesign the stewardship pages (S6, #172): Administration, Operational settings, System status, the Moderation queue, DM inspection and Revision review in the Dusk frame, with staff "Make owner…" and "Take ownership…" (#300), styled confirmations on these pages, one combined confirmation when saving Operational settings, and plain-language sensitive-access notices. DM inspection can be submitted again: choosing the two people used to block the form.

- Finish You (S5b, #171): settings copy, styled confirmations for passkeys, recovery codes and MFA, and "Announce new messages" (All, Only messages to me, Off) saved on the device. One shared session answer for the page, with a visible failure and Try again (#317), and the "Member since" line no longer shifts the section list while it loads (#321).

- Hand a room on from a member's profile card (#300): "Make owner of #room…", shown only when the server's `can_transfer_ownership` allows it, after step-up; Activity shows `room_ownership_received` and `room_ownership_removed`. Profile card actions that ask first keep the card open to show their result.

- Keep traces of browser tests that passed on retry, in CI (#315).

- Reconnect the live event stream after going back to a page from the browser's back/forward cache (#323). The stream is closed when the page enters the cache, and on return the page shows "Reconnecting" at once, checks the session, and reopens the stream from its last position, so nothing is missed or shown twice. No server change.

- Leaving a page no longer logs cancelled requests as errors (#270). Requests still in flight are aborted when the page is left, and quietly: no message, toast or console error. A page restored from the back/forward cache works again at once, and controls that were waiting on a request are re-enabled. No server change.

- Message search can be limited to one room, and the excerpt now centres on the first match (#283). `POST /api/v1/search/messages.php` accepts an optional `room_id`; a room the caller can't search answers `404 room_not_found`, like a missing room. **The excerpt window changed:** a message longer than 320 characters now shows up to 320 characters around its first match, with ellipses where it was cut, instead of always its first 320 characters. Results add `excerpt_matches` (start and length of each match in the excerpt, in UTF-16 code units) so clients can highlight without markup. Matching is unchanged (`websearch_to_tsquery('simple', …)`); excluded words are never marked. Additive to API v1; no migration.

- Set the maintenance max age in Operational settings (#312). `maintenance_max_age_hours` (1–720) in `GET`/`POST /api/v1/admin/settings/…` decides when System status and `/metrics.php` report maintenance as overdue. Until a value is saved, `MAINTENANCE_MAX_AGE_HOURS` (default 26) applies as the fallback default, so upgrading changes nothing; saving `null` clears the setting again. The response adds `maintenance_max_age_source` (`setting` or `environment`), and system status adds `maintenance.maximum_age_source`. Apply migration 0060.

- Show push queue health and backup freshness on System status and in `/metrics.php` (#310). `GET /api/v1/admin/system-status.php` adds `push` (queue counts, the oldest due delivery, last sent, and `overdue` when a due push has waited over 300 seconds; push that isn't configured is neutral) and `backups` (the latest run and latest success, with `overdue` against the new Operational setting `backup_max_age_hours`, 0–720, default 26, 0 = off). `bin/chitchat-backup` records each run in `backup_runs` after the dump, best-effort: if the database can't be written, the backup still succeeds unchanged, prints a warning, and the status shows `unknown`. No personal data is recorded; the newest 100 runs are kept. Apply migration 0059.

- Reconnect the live event stream after an upgrade (#301). Browsers give up on an event stream for good when a reconnect is answered with an error, such as the 503 served during an upgrade. Open chat and Direct tabs then said "Reconnecting" until reloaded. The page now checks the session and opens a new stream after a growing wait (1 s up to 30 s, at most every 30 s while the tab is hidden, at once when it becomes visible or the browser goes back online). It resumes from the last position, so nothing is missed or shown twice. A session that has ended signs out instead, and a forced sign-out or leaving the page stops it. A long outage is announced once to screen readers. No server change.

- Tell clients whether a room's ownership may be transferred (#302), so the ownership-transfer screens (#277) offer only what would succeed. `GET /api/v1/users/profile.php` with `room_id` adds `moderation.room.can_transfer_ownership`. `GET /api/v1/admin/rooms/snapshot.php` adds `can_transfer_ownership` to each member row and `can_take_ownership` to the room. The flags use the transfer's own rule, now shared with `POST /api/v1/rooms/transfer-ownership.php`, whose behaviour is unchanged. They mean "allowed now, after step-up", and they consider a ban only for viewers who can already see bans. Additive to API v1; no migration.

- The web client uses settled resume (#286). When the server advertises `capabilities.realtime_settled_resume`, the chat and Direct pages open the stream with `resume=settled`, drop events a reconnect resends (by `data.id`, at most 1,000 remembered), and count live unread messages with `unread_settled_message_id` and `unread_counted_ids`, so a late-committing message is neither missed nor counted twice. A saturated count (99+) stays as it is until the next list fetch or read.

- Never skip an event that commits after a later one (#286). Event ids are assigned when an event is written but become visible at commit, so a lower id could commit after a higher one had been streamed and was then missed until a reload. A stream opened with `GET /api/v1/events/stream.php?resume=settled` sends each event once and uses a settled resume position as its SSE `id:`, which every visible event at or below it has already been sent. A reconnect may resend events above that position; clients drop them by `data.id`. Correctness never depends on bare `id:` lines. `GET /api/v1/rooms/list.php` and the join response add `unread_settled_message_id` and `unread_counted_ids` (at most 100), so live unread counting neither counts a message twice nor skips a late one. Advertised as `capabilities.realtime_settled_resume`. Without the parameter, the stream and `unread_through_message_id` behave exactly as before. A writing transaction open for over two minutes is passed with a logged warning, so a stuck session can't freeze reconnects. Web sessions now end after 60 seconds idle inside a transaction, so ChitChat's own sessions never trigger that; see `INSTALL.md` for other roles and `pg_read_all_stats`. Additive to API v1; no migration.

## [3.9.0] - 2026-11-12

A privacy fix for the event stream, room ownership transfer, and the next stages of the Lantern redesign (the Rooms, Direct, Activity and search lists, and You in sections), plus fixes for unread counts and slow reconnects. Additive to API v1, with three forward-only database migrations (`0056` to `0058`) and no configuration changes. Nobody is signed out. Run the read-only owner check before upgrading, and stop application traffic for the migration. See the [`v3.9.0` release notes](docs/releases/v3.9.0.md).

- Redesign You into six sections with their own addresses (S5a, #171): a list pane with the person, Stewarding for staff and Sign out last; one section at a time; a list-then-section stack on phones. Old anchors and deep links land in their sections. Profile shows the username, "Member since" and a moderator's username request. No setting or step-up changes.

- Redesign the Rooms, Direct, Activity and search lists (S4, #170): lists of links, groups, presence, row times and states, an "@" with a mention card, day headings in Activity, and highlighted matches with scope chips in search. The Direct list refetches only when something changed (#270).

- Run the multi-process database race tests nightly in a repeat matrix (#271).

- Let administrators and room owners transfer a room's ownership with `POST /api/v1/rooms/transfer-ownership.php` (#273), so a room whose owner left or closed their account can be handed on inside ChitChat. An administrator can also take over a room they aren't in, even an invite-only one. Requires step-up; audited; both owners are told unless they made the change themselves or the previous owner's account is closed or closing. A room can now have only one owner, enforced by the database. Apply migration 0058, which first checks for rooms with two owners and stops, naming them, if it finds any (nothing is changed). Operators can run this read-only check beforehand: `SELECT room_id, COUNT(*) FROM room_members WHERE role = 'owner' GROUP BY room_id HAVING COUNT(*) > 1;` (it must return no rows).

- Add `user.available` and the blocking `relationship` (`blocked_by_me`, `messaging_available`) to each row of `GET /api/v1/direct-messages/conversations.php` (#274), so the Direct list can show blocked, unavailable and closed conversations without a request per row. Same semantics and privacy as `block-status.php` for an available person; for an unavailable one, messaging is reported unavailable and only the viewer's own block is shown; no ban or raw account state is exposed. Additive to API v1.

- Stop the event stream rescanning old events on every poll (#281). A connection resuming from an old cursor, or a fresh one, now moves past retained events it can't see once no event is still being published, and remembers that position across reconnects with a bare `id:` line. With 200,000 such events, polls after the first drop from about 0.7 s to under 2 ms. Replayed messages also carry the sender's current name after a moderator replaced it. No migration.

- Start the room read position when an account joins or creates a room (#268). Before, a member who never sent a read saw `unread_count: 0` in that room forever, and a rejoin counted the whole absence as unread. Apply migration 0057, which starts existing members without a read position at the room's newest message. Room list entries and the join response also carry `unread_through_message_id`, the newest message the unread count covers, so a client adding live messages never counts one twice (#279).

- Fix a privacy leak in the event stream (#276). Retained events were replayed with the message text as it was sent, so a member who joined a room later, or reconnected after being offline, could receive text that had since been deleted (including by a moderator) or edited, also inside a reply's quote and in direct messages. Room events now start at the account's current membership, and replayed message events are served from the message's current state. No migration; no API shape change.

- Add `unread_mention_count` to each joined room in `GET /api/v1/rooms/list.php` (#266): unread room mentions after the account's read position, from senders it doesn't ignore, capped at 100. Reading the room clears it without marking the notification read. This replaces deriving the room list's "@" from the newest notifications, which missed older ones. Additive to API v1. Apply migration 0056, a partial index on unread room-mention notifications.

- Fix a deadlock between a moderator removing someone's profile picture and that account requiring a new username for the moderator (#262). `avatar_key` is unique, so clearing it is a key change; the removal now locks through the same actor/target ID order as other staff key changes. No migration.

## [3.8.0] - 2026-11-12

The room and direct-message lists and new sign-in screens (Lantern redesign S2c and S3), moderator-required username changes, installation icon presets and a seasonal sign-in decoration, additive to API v1, with three forward-only database migrations (`0053` to `0055`) and no configuration changes. Nobody is signed out. See the [`v3.8.0` release notes](docs/releases/v3.8.0.md).

- Let Global Moderators and up require a new username for an offensive name (#164). The name is replaced at once by a neutral placeholder; the account keeps reading and signing in (also with its previous name) but gets `403 username_change_required` on writes until it chooses a new name with `POST /api/v1/account/username.php`. The removed name is reserved while pending and for a configurable `username_reservation_days` (default 365) after. Adds capability `moderated_username_change`, SSE `user_renamed`, notification `username_change_required` and resolution code `username_change_required`. Apply migration 0054. See [docs/api/username-change.md](docs/api/username-change.md).

- Let a Super-Administrator choose the sign-in screen's seasonal decoration (`off`, `winter`, `spring`, `celebration`) by hand in operational settings (#242). Published as `session.php` → `sign_in_decoration` (`null` when off); changes are audited. Apply migration 0055.

- Add approved installation icon presets with compact favicon artwork and a bundled-font initial that follows administrative name changes. Unsupported initials preserve the existing icon while the rename succeeds with a notice and audit. Apply migration 0053; uploads retain their existing background controls.

- Redesign the room and direct-message lists (S2c): a list pane on desktops, an overlay on tablets and a list-then-conversation stack on phones; nothing is opened or marked read behind the phone list; conversation headers with presence; an unread badge on the rail's Direct tab; a one-row direct-message header on phones with Report and Block under "More actions".

- Redesign the sign-in, registration and restoration screens (S3) around the installation's own icon and name, with an inline community-rules error. A "signed out from another device" line always wins over a later generic one and is announced.

- Name rail tabs with unread counts from their visible label first (WCAG 2.5.3).

- Make staff actions' account-row locks deadlock-free: only key changes lock a users row FOR UPDATE, in actor/target ID order (#248).

- Add an accessibility statement (docs/accessibility.md) and an "Accessibility problem" issue form (#219); refresh INSTALL.md and the operator guides; the manual accessibility review is now an optional checklist, not a release gate.

- Cancel superseded pull-request CI runs; main runs are never cancelled (#244). Bump PHPStan to 2.3.5.

## [3.7.0] - 2026-11-10

Signed-in sessions with remote sign-out, optional authenticator-app MFA, and the first major part of the Lantern redesign (conversation view, navigation frame, Activity and You), additive to API v1, with two forward-only database migrations (`0051` and `0052`). **Everyone must sign in again once after upgrading**; announce it first. See the [`v3.7.0` release notes](docs/releases/v3.7.0.md).

- Add optional authenticator (TOTP) MFA for enrollment, login, restoration, privileged confirmation and password reset. Apply migration 0052. Keys can come from a recommended server ring or an explicitly warned Super-Administrator DB-key setting; server keys win. The print-only generator, bounded dry-run rotation and key escrow/restore instructions are in docs/operations/totp.md. Factor changes invalidate cached privileged confirmations across sessions without signing those sessions out.

- Re-check an SSE login after fetching its event batch; discard the batch and send the connection's existing session_revoked reason when revocation committed during the fetch/check gap. Other signed-in devices keep their streams (#233).

**Upgrade action: everyone will need to sign in again once after this update.**
Migration 0051 replaces unregistered PHP logins with the signed-in session registry.
Guest visitors must restart guest access. Tell participants before upgrading using
the [ready-to-post announcement and upgrade notes](docs/operations/session-registry-upgrade.md).

- Add an enforced registry of server-issued logins with private list/revocation, atomic push cleanup, and per-connection SSE revocation. A revoked holder receives HTTP 401 session_revoked; password/version invalidation retains its existing behavior. Add capability signed_in_sessions, safe client hints, 50-login cap and seven-day retired-record cleanup.

- Recognize mentions followed by sentence punctuation using the longest mentionable username, shared by room/DM notification resolution and browser rendering. Preserve real trailing-punctuation names, room broadcasts, literal message bodies and email boundaries.

- Redesign the conversation view (S1): Lantern bubbles with day headings and one image box; the transcript is a single Tab stop with arrow/Home/End navigation and an actions menu; quiet live announcements (bursts summarized, edits and reactions silent) and the full date in each message's accessible label.

- Give every signed-in page one navigation frame (S2a/S2b): a rail on tablets and desktops and a bottom bar on phones, Stewarding for staff; the notification bell becomes Activity and the account menu becomes You, with Sign out at most two steps away.

- Add the shared Lantern interface icons and a `--warning` amber token; warnings use a triangle and errors an octagon.

- Keep primary and danger button labels readable on hover and press in every scheme and theme, with a dedicated `--signature-hover` token.

## [3.6.0] - 2026-11-09

Administrator-managed installation icons, keyboard-visible suggestion lists, and the server side of ChitChat Mobile sign-in (Android passkeys and browser hand-off, both off until configured), plus two sign-in and restoration fixes. Additive to API v1, with two forward-only database migrations (`0049` and `0050`); back up before upgrading. See the [`v3.6.0` release notes](docs/releases/v3.6.0.md).

- Add a Super-Administrator installation icon setting with bounded PNG/WebP normalization, server-rendered previews, maskable-safe artwork, native bootstrap metadata and cookie-free favicon fallback. Apply migration 0050; icon bytes travel in database backups. Uploads require GD with PNG/WebP support.

- Serialize web account restoration with closure finalization by locking the pending closure before the account. Recheck the deadline after any lock wait; expired or finalized completions preserve the account state and role snapshot.

- Preserve the original web OIDC browser session when a Strict cookie is withheld on the provider return. The cookie-free recovery page runs before PHP session startup; invalid or replayed state still fails closed, and the default Lax path stays direct.

- Add opt-in native browser OIDC handoff with explicit consent, PKCE/state, isolated app/browser sessions, atomic one-use purpose effects, and bounded native MFA/sign-up continuations. Apply migration 0049. Enable only with trusted apps and matching HTTPS application/provider callback origins; capability discovery also requires the integrated confirmation page. Committed Nginx examples redact native queries; deployment and signed-device acceptance remain separate.

- Add opt-in Android passkey certificate origins through NATIVE_ANDROID_APPS, preserving existing password-first MFA and the web origin. Publish grouped credential-only Digital Asset Links through a documented exact Nginx mapping (existing static files win); no deployment is performed. Native capability discovery requires configured WebAuthn and nonempty trust. Signed-device acceptance remains separate from fixture/CI proof; native OIDC handoff has its own installation requirements.

- Make the active `@` mention and `/` command suggestion visible: an accent wash plus a non-colour start-edge bar in every scheme and theme, forced-colours and Contrast outlines, scroll-into-view while cycling, and hover sharing the same single highlight.

- Explain under Alerts that the device decides where notifications appear and how long they stay, with the Windows, macOS and Android settings.

- Document NetBSD with rc.d, cron and Apache plus PHP-FPM (`docs/operations/netbsd-apache.md`, `deploy/netbsd/`), and make the attachment tests portable to Windows.

## [3.5.0] - 2026-11-09

The new Lantern look shared with ChitChat Mobile, rebuilt push notifications and opt-in direct-message alerts, additive to API v1, with four forward-only database migrations (`0045` to `0048`) and the `react/dns` dependency; back up before upgrading. See the [`v3.5.0` release notes](docs/releases/v3.5.0.md).

- The web client adopts ChitChat Mobile's Lantern look as the default scheme: tokens, a self-hosted Bricolage Grotesque display font, icons, a favicon, and a web app manifest for installation. Layouts are unchanged, and the other schemes stay selectable with explicit choices kept. Earlier Lounge picks can't be told apart from no choice and move to Lantern, with a one-time note pointing to Appearance.

- Stop pinning `APP_VERSION` in the environment template so health and session discovery default to the deployed release. If your `.env` sets `APP_VERSION`, remove it (recommended) or update it; keep explicit overrides only for custom builds. Release publication rejects active template pins.

- Add staff user filters/counts and sign-in cursors, account-filtered audit entries, and scoped subject-case history for Stewarding.

- Opt-in incoming DM alerts (default off) create content-free timeline notices for new text/files, share one delivery event with overlapping mentions, and follow exact conversation read acknowledgments. Apply migration 0048. Existing preference requests preserve the new choice; clients can detect its boolean field.

- Web Push registrations gain validated P-256/auth keys, public-destination DNS checks and pinned HTTPS delivery, exact private-provider exceptions, atomic device limits/rotation, session-bound logout cleanup, additive event IDs/kinds/bindings, and browser stale-push/offline-logout protection. Apply migration 0047. Existing clients may ignore additive response/payload fields; explicit resolver-file overrides are available for Windows hosts.

- Push dispatch records per-device outcomes with atomic leased claims, bounded retry/backoff, read and permission rechecks, explicit 30-minute attention / six-hour other lifetimes, and corrected non-default-port VAPID authentication. Apply migrations 0045–0046 and keep the dispatcher scheduled; existing push payloads stay compatible. Provider acceptance is best effort and can duplicate after a worker crash.

- An optional commit-woken `bin/dispatch-web-push --listen` loop, with database reconnect/backoff and graceful shutdown, supplements the supported timer mode. The timer example now runs every 15 seconds instead of 30. A listener systemd service is documented only: installing or starting it is a maintainer decision.

## [3.4.0] - 2026-11-09

The second native-client readiness release, additive to API v1, with four forward-only database migrations (`0041` to `0044`); back up before upgrading. See the [`v3.4.0` release notes](docs/releases/v3.4.0.md).

### Added

- Installation community rules, privacy policy and legal notice: hosted Markdown or external links, agreement at registration, provider sign-up and guest start, server-versioned re-agreement that pauses only new content, and an information-only notification for material privacy changes. Discovery is via `policies` and `user.rules` in `session.php`.
- Reporting a person (username, profile picture or behaviour) from profile cards and direct-message headers, with room- or global-scoped cases, a retained picture snapshot shown blurred to moderators, an ignore and block offer, and a "Profile picture removed" outcome.
- Self-service password recovery with a single rotating recovery key per password account (shown once, replaceable after confirming identity). Resets still require an enabled second factor, never grant elevated access, and sign out every other session. Administrator resets invalidate the key.
- `APP_ORIGIN`, the canonical public origin for absolute links.
- Room/direct attachment metadata includes nullable oriented display dimensions and an optional bounded WebP rendition with a same-origin preview URL. New previews use a maximum 1024 px long edge, preserve aspect ratio without upscaling, strip source metadata, and show GIFs as a static first frame. Authorized rendition downloads support private ETag revalidation; original downloads remain compatible.
- An optional bounded image-preview backfill CLI with dry-run, table-specific cursors and the existing maintenance-cleanup lock. Migration `0044_attachment_image_previews.sql` adds nullable metadata without processing existing files.

### Fixed

- No-op global imports no longer put PHP compiler warnings ahead of room/DM download bytes, SSE events, metrics text or administration-role JSON when error display is enabled. A guard checks public PHP routes against recurrence.
- An ordinary password change checks the current password and session inside its transaction, so it can't interleave with a recovery reset.

### Operator notes

- Backfill is an explicit host change: the maintainer decides whether and when to run it. Deployment and scheduled maintenance never start it automatically. See [image-preview backfill](docs/operations/image-preview-backfill.md).
- Rendition generation requires GD with WebP/source-codec support. For large-photo previews, PHP-FPM should have `memory_limit` of at least `256M`, sized for the workload; the common `128M` setting can skip a preview while still returning header dimensions. Original uploads stay accepted when rendering is unavailable.
- Continue backing up PostgreSQL and complete attachment storage together, including the new private renditions.
- Set `APP_ORIGIN` behind a TLS-terminating proxy, and upgrade every web node before publishing hosted rules or a privacy policy.

## [3.3.0] - 2026-11-08

The first native-client readiness release, additive to API v1, with one forward-only database migration (`0040_room_activity_index.sql`, an index); back up before upgrading. See the [`v3.3.0` release notes](docs/releases/v3.3.0.md).

### Added

- HTTP 429 `rate_limited` and `login_throttled` responses include `error.retry_after_seconds` and a `Retry-After` header.
- `session.php` exposes the upload policy (`attachments`) to members, and public installation metadata (`application`, `capabilities`) to everyone.
- Joined rooms in `rooms/list.php` report `active_count` (other people present now) and `last_activity_at` (newest visible message).

### Fixed

- Uploads larger than PHP's whole-request limit return `413 attachment_too_large` with `error.max_bytes` instead of a field error, and every size rejection reports the effective limit.
- Username prefix searches (mentions, direct-message recipients, administration, inspection) treat `_`, `%` and `\` literally.
- `privacy.message_revisions.participant_notification` reports `true`, matching the review notification the server sends.

### Changed

- Upload quotas are documented as counting attempts, rejected ones included (unchanged behaviour).

## [3.2.1] - 2026-10-05

A cosmetic update with no database migration. See the [`v3.2.1` release notes](docs/releases/v3.2.1.md).

### Changed

- Tidied up Operational settings:
  - The lockdown message has room to write in.
  - Saving the policy is a bar under its cards.
  - The application name sits beside registration protection instead of filling a full-width card.
  - Cards in a row share one height, and headings sit closer to their content.

## [3.2.0] - 2026-10-05

Guest access and creating rooms from Administration, with one forward-only database migration (`0039_guest_access.sql`); back up before upgrading. See the [`v3.2.0` release notes](docs/releases/v3.2.0.md).

### Added

- Added **Create room** to Room administration, for Super-Administrators, Administrators and Chat Admins. It asks for the same settings as in the chat and then opens the new room's settings, members and invitations. The Rooms tab now shows for them even before the first room exists.
- Added **guest access**, off by default. A Super-Administrator can let visitors look around without an account. Each visit is a numbered guest ("Guest 0042"), whose number is never reused.
  - A guest lasts one browser session. It ends after two idle hours, after 24 hours at most, when the guest leaves, or when guest access is switched off.
  - Rooms choose whether guests may not enter, may read, or may also write. Only public rooms without a minimum age qualify.
  - Guests cannot send or receive direct messages, ping, mention or be mentioned, upload, search, or hold a role.
  - Global moderators can end a guest's session, or block guests from that connection for an hour, a day or a week, without seeing the address.
  - Starting a guest session solves the registration proof-of-work puzzle and is rate-limited per address, with at most three guests per connection at a time. Guests also post more slowly (`guest_room_send`).
  - The sign-in page offers **Look around as a guest** while guest access is on, and the room settings (when creating a room, and in Administration) gain a **Guests** choice.
  - Guests wear a dashed **Guest** badge and outline wherever their name appears, and members see them in their own **Guests** group in the members panel.
  - A guest sees a banner and a welcome notification that point to registration. Direct messages give way to an invitation, and rooms they may only read say so in place of the message box.
  - Appearance choices made as a guest last only for the visit. **Create an account** ends the visit and opens registration.
  - The profile card offers global moderators **End guest session** and **Block guests from this connection…**. Operational settings gain the **Guest access** switch.
  - Migration `0039_guest_access.sql`; see [Guest access](docs/api/guest-access.md).

### Fixed

- Fixed the Search button under "Invite a user" in Room administration running past the edge of its card on mid-sized screens.

## [3.1.0] - 2026-10-05

Moderating in place and muting, with one forward-only database migration (`0038_user_mutes.sql`); back up before upgrading. See the [`v3.1.0` release notes](docs/releases/v3.1.0.md).

### Added

- Added a **Moderation** part to the profile card behind every name, showing only what the viewer may do to that person. In the open room: make or remove a room moderator, mute, or remove from the room. Everywhere: sign out, mute, ban, lift a ban or mute, and open the person in Administration.
- Added **muting**. A muted person can still sign in and read but cannot post, edit, react, ping, upload, or show as typing; muted everywhere also stops sending direct messages. Room owners and moderators mute in their room, Global Moderators and up everywhere. The person is told why and until when, in a notification and in place of the message box. Migration `0038_user_mutes.sql`.
- Bans and mutes take a preset or custom length (minutes, hours, or days, with the end time shown) and an optional reason. Muting in a room, banning, and removing from a room can **let the room know** with a neutral line such as "Alex was muted in this room for 1 hour.", without the reason or the moderator's name.
- Added actions to cases in the moderation queue: **Delete message**, **Mute author**, and **Ban author**, offered only where the moderator may act. Each also closes the case with the matching outcome (content removed, account restricted) and the note, so “content removed” no longer only records a label.
- Added **Delete** on other people's messages in rooms for everyone allowed to moderate the room, so a moderator no longer has to report a message to act on it. It asks for confirmation with an optional reason for the audit log; everyone sees "Message deleted by a moderator." and the author is told as before.

### Changed

- Moderation now follows ranks: member, room moderator, room owner, Chat Admin and Global Moderator, Administrator, Super-Administrator. Moderators act only on lower ranks, so a room moderator can no longer delete the room owner's or global staff's messages, and an owner no longer global staff's. Only Super-Administrators act on their equals, which also means only a Super-Administrator may sign out, ban, reset the password of, or change the roles of an Administrator.
- Signing someone out, banning, and lifting a ban no longer ask for the moderator's password (privileged step-up). They are reversible and audited; changing roles and resetting passwords still ask.
- Google and Twitch buttons (sign-in, restore, Sign-in methods, confirming a sensitive action, and the picture button) now show the provider's logo, drawn in the page, so nothing is fetched from either company.

### Fixed

- Fixed the Report message dialog's buttons looking different from each other in rooms and direct messages (#126).

## [3.0.0] - 2026-10-04

Usability release with thirteen forward-only database migrations (`0025` to `0037`); back up before upgrading. See the [`v3.0.0` release notes](docs/releases/v3.0.0.md).

### Added

- Added a typing indicator: "Alex is typing…" above the composer in rooms and direct conversations. It carries no text, expires within seconds, is sent for room members only (and in direct conversations only while the two may message each other), never for `/commands`, and never shows people you ignore. It can be turned off on the Account page, and then works both ways: nobody sees you typing, and you see nobody typing. Migrations `0036_typing_event.sql` and `0037_share_typing.sql`.
- Added slash commands in rooms: typing `/` lists them, like `@` lists people. New are `/help` (commands and formatting), `/dm name message` (send a direct message without leaving the room, or open the conversation), `/topic text` (change the room's info line; room owners and room administrators) and `/shrug message`; `/me` and `/ping` are unchanged. A formatting marker right after a backslash now stays literal, so `¯\_(ツ)_/¯` survives.
- Added **Use my Google picture** / **Use my Twitch picture** on the Account page's Profile picture card, for connected providers. Only that click asks the provider for the picture, never sign-in or sign-up; the server fetches it once from the provider's own image host, and it goes through the usual crop step and re-encoding. Migration `0035_avatar_imports.sql` keeps it for up to 15 minutes in between.
- Added message formatting and clickable links. Messages show `*bold*`, `_italic_`, `` `code` ``, fenced code blocks and `> ` quotes, and http/https links open in a new tab (`rel="noopener noreferrer nofollow"`; no link previews). Formatting is built as page elements, never HTML, and markers only count when they hug a word, so `2 * 3 * 4` and `snake_case` stay as typed. Stored message text is unchanged.
- Added unread markers for rooms. Joined rooms with new messages are bold in the room list with a count (up to "99+"); opening one shows a **New messages** divider above the first unread message. Reading further up no longer gets interrupted by arriving messages: a **Jump to latest** button appears instead. The read position is kept per account on the server (`POST /api/v1/rooms/read.php`; migration `0033_room_reads.sql`).
- Added ignoring people in rooms, from the profile card (**Ignore in rooms** / **Stop ignoring**). Their room messages collapse to a single line you can open, their pings are hidden, and their mentions and pings no longer notify you or count as unread. They are not told, and nothing changes for anyone else; direct messages keep using blocking. Migration `0034_user_ignores.sql`.
- Added signing in and signing up with Google or Twitch. Connect a provider on the Account page, then use **Continue with Google/Twitch** on the sign-in page; someone new continues with a provider, chooses a username and has an account without a password. Such accounts confirm sensitive actions by signing in with the provider again in a small window, can set a password later on the Account page, and restore a closing account through the provider. ChitChat asks the provider only for an account identifier (not anonymous: see INSTALL.md), never an email address, name, or picture, and verifies every sign-in token itself. Bans, maintenance lockdown, and multi-factor authentication apply as with a password; connecting or disconnecting requires privileged step-up. Each provider is off until its client ID and secret are configured (see INSTALL.md). Migrations `0031_sign_in_providers.sql` (connected providers, signing keys) and `0032_password_less_accounts.sql` (`users.has_password`).
- Added a Password card to the Account page for changing the password, or setting one on an account created through Google or Twitch.
- Added a maintenance lockdown for Super-Administrators in Operational settings. While it is on, nobody can sign in, register, or restore an account, except Super-Administrators, who can always sign in to switch it off again. A configurable message appears on the sign-in page and as a banner for everyone still signed in (updated live). Switching it on can optionally sign everyone else out at once. It requires privileged step-up and is audited. Migration `0030_maintenance_lockdown.sql` adds the settings.
- Added profile pictures and a profile card. Upload a picture on the Account page and crop it in the browser; ChitChat then shows it instead of your initials next to your messages, in member and conversation lists, and in the account menu. The server stores its own freshly encoded 256 × 256 copy (no photo metadata such as location; JPEG, PNG, or WebP only, never SVG). Clicking any name now opens a small profile card with the person's picture, staff badge, and when they joined, next to **Send direct message**; Global Moderators and administrators can remove an inappropriate picture from it, which the person is told about. Pictures are included in backups and the personal data export and deleted when an account is permanently closed. Profile pictures need the PHP GD extension with WebP support; without it ChitChat keeps showing initials. Migration `0029_avatars.sql` adds the avatar columns and the notification kind.
- Added room deletion, in two stages so mistakes can be undone and evidence is kept. Super-Administrators, Administrators, Chat Admins, and a room's owner (not its moderators) can delete a room on the room administration page; it disappears for everyone at once and its members are notified. It can be restored under **Deleted rooms** until maintenance removes it permanently after a grace period (a new Operational setting, 30 days by default, 0 keeps deleted rooms). Removal takes the room's messages, attachment files, memberships, and pings with it; moderation reports keep their evidence. Deleting and restoring require privileged step-up and are audited. Migration `0028_room_deletion.sql` adds the setting and notification kinds and lets moderation cases outlive a removed room.
- Added a name menu: clicking a person's name (message authors, @mentions, the members panel, search results, moderation cases, and room administration) offers **Send direct message**, which also starts a brand-new conversation. When messaging is blocked, it says so instead of leading to a dead end, and your own name links to your account.
- Pings are no longer a short pop-up that is easy to miss. Each `/ping` is stored and shown in the room as a private notice that only its sender and target see ("You pinged Alex: …" / "Root pinged you: …"), on every device and after a reload. A ping also reaches someone who is offline: it appears in their notifications (linking straight to the ping) and is pushed like a mention, with its own switch under push settings. Pings follow room-message retention and are included in the personal data export. Migration `0026_room_pings.sql` adds the `room_pings` table and the `pinged` notification kind.
- Added colour schemes, chosen per device in the account menu or on the Account page, each with a light and a dark variant: **Lounge** (the default), **Dusk**, **Ember**, **Rosé**, **Midnight** (OLED black), and **High contrast**. Every scheme meets WCAG AA contrast; High contrast meets AAA and underlines links in text.
- Added a per-account date and time format on the Account page: keep Automatic (your browser's language), or choose a format region such as German (Germany) and a 24-hour or 12-hour clock, with a live preview. The choice follows your account to every device, every date in ChitChat now goes through one shared formatter, and the time zone stays your device's. Migration `0027_date_time_preferences.sql` adds the two account columns.
- Added sounds for pings, mentions, and new direct messages: short chimes made in the browser (no audio files, no third party), each with its own switch under **Sounds on this device** in the account menu, all on by default. While ChitChat is in a background tab, the tab title also counts what needs you, for example "(2) Ping from Alex". Browsers only allow sound after you have interacted with the page, so the sound adds to the visible notice and never replaces it.
- Added Tab completion for names in the chat and direct-message composers: type the start of a name and press Tab, again to cycle through matches (recent speakers first). A name that opens a message is completed IRC-style as "Name: ". Tab still moves focus when nothing matches, and Shift+Tab always leaves the composer.

### Changed

- Reworked the chat page's navigation. The sidebar now holds only rooms (one line each, with an invited, age, or privacy marker only where it matters) and your recent direct messages with unread counts. The room header became a top bar with members, search, notifications, and an account menu. The members list moved into a panel that opens on demand and is remembered per device. The bell previews your newest notifications. The account menu holds Account, Administration, the light/dark mode, and Sign out. On phones, rooms and conversations open in a slide-in drawer, and members and the account menu open as sheets from the bottom.
- Renamed "Privacy notifications" to "Notifications", since the page also lists @mentions.

### Fixed

- Fixed the Operational settings layout: panels now share the full width evenly instead of leaving gaps and stacking flush, and wide panels lay their fields out side by side. The administration and moderation pages use the full browser width.
- Fixed slash commands such as `/me` breaking across lines in chat notifications.
- Fixed Shift+Tab in the composer selecting an @mention suggestion instead of moving focus back.
- Fixed message avatars picking their colour from the username instead of the account, so the same person now looks the same in messages, members, and conversations.
- Fixed the room list going stale: rooms that are created, renamed, or deleted, and rooms an account joins, leaves, is invited to, or is removed from, now update in open chat tabs without a reload. A new contentless `rooms_changed` realtime event prompts clients to re-fetch the authorized room list, so private and unlisted rooms are never announced to people who cannot see them. Migration `0025_rooms_changed_event.sql` allows the new event type.

## [2.4.0] - 2026-10-04

Maintenance release with no database migration. See the [`v2.4.0` release notes](docs/releases/v2.4.0.md).

### Added

- Added an emoji picker to the room and direct-message composers: a smiley button inside the message field opens a searchable picker of 240 common emoji in six categories, with a recently used row saved on the device. It inserts at the caret, is fully keyboard operable, and needs no third-party code. Message reactions keep their fixed set of six (#101).

### Changed

- Gave the interface a warmer, more distinctive look: ivory/teal and ink/mint themes, an illustrated welcome screen, decorative speaker initials, quieter navigation, and cohesive room and direct-message composers, carried through the account, search, moderation, and administration pages (#102).

### Fixed

- Fixed replies and the composer overflowing on narrow screens, and an empty conversation misplacing its content in the chat layout (#102).

## [2.3.0] - 2026-10-04

Maintenance release with no database migration. See the [`v2.3.0` release notes](docs/releases/v2.3.0.md).

### Added

- Added a light theme and a **Theme** setting (System, Light, Dark) in the chat sidebar and on the account page. The default follows the device's light or dark setting; an explicit choice is saved on the device and applied before the page paints. Every color is now a theme token, and the light palette meets WCAG AA contrast (#99).

## [2.2.0] - 2026-10-04

Maintenance release. Applies one forward-only migration, `0024_application_name.sql`. See the [`v2.2.0` release notes](docs/releases/v2.2.0.md).

### Added

- Added an **Application name** setting to Operational settings: a Super-Administrator can rename the installation, with `APP_NAME` as the server default. The name is used consistently in page titles and headings, passkey prompts, push notifications, exports, and status output, and several texts that hardcoded "ChitChat" now use it. Migration `0024_application_name.sql` adds the setting (#96).
- Added a small "Powered by ChitChat!" footer linking to the project repository on every page (#97).

### Maintenance

- Fixed an intermittently failing passkey unit test whose generated key coordinates could be one byte short (#96).

## [2.1.0] - 2026-10-03

Maintenance release with two maintainer-requested features and interface fixes. Applies one forward-only migration, `0023_registration_protection.sql`. See the [`v2.1.0` release notes](docs/releases/v2.1.0.md).

### Added

- Added unobtrusive registration bot resistance: a hidden decoy field, a minimum form fill time (default 3 seconds), and a small proof-of-work puzzle the browser solves in the background (default 16 bits, about a second). There is no third-party CAPTCHA and no visible puzzle. Migration `0023_registration_protection.sql` adds the settings (#94).
- Added a **Registration protection** section to Operational settings, where a Super-Administrator can override the per-IP registration limit, the minimum fill time, and the proof-of-work difficulty. Empty fields use the server defaults from the environment (#94).
- The chat and other pages now fill the browser width, a **Menu** button on phones reaches search, direct messages, privacy notifications, account, administration, and sign-out, and attachments use a paperclip button inside the message field (#93).

### Fixed

- Fixed search, direct messages, privacy notifications, account, administration, and sign-out being unreachable from the chat page on phones, where the sidebar footer was hidden (#93).
- Fixed checkboxes rendering on a line of their own above their label text, as on the push-notification "Notify me when I'm mentioned" option and the account-closure confirmation (#92).

## [2.0.2] - 2026-10-03

Bug-fix release. No new feature and no database migration. Makes the locked dependencies installable on PHP 8.2 and 8.3 again, and fixes chat layout and message-highlight bugs found while stabilizing the browser test suite. See the [`v2.0.2` release notes](docs/releases/v2.0.2.md).

### Fixed

- Fixed the Composer lock requiring PHP 8.4.1 or newer despite ChitChat supporting PHP `^8.2`: `symfony/options-resolver` `v8.1.0` (via `minishlink/web-push`) is replaced by `v7.4.8`, and the lock now resolves against a PHP 8.2 platform so it cannot drift past the supported minimum again (#85).
- Kept the room-chat composer in view: the chat page is now one viewport tall and only the message list scrolls, instead of the page growing with the conversation and pushing the composer below the fold. Reading position is preserved across message-list updates and when loading older messages (#89).
- Kept the direct-message composer in view by bounding the conversation's height, while the privacy notice above it keeps its full size (#90).
- Fixed reply-preview, search-result, and mention-notification highlights disappearing whenever the message list re-rendered (#86).

### Maintenance

- CI runs PHP static checks and PHPUnit on PHP 8.2, 8.3, and 8.4, and publication validation requires each version's result (#85).
- Made the browser end-to-end suite reliable: it is served through Nginx and PHP-FPM as in production, specs are safe to retry, and a single failed attempt is retried automatically (#83, #86, #87, #88).

## [2.0.1] - 2026-08-23

Bug-fix release. No new feature and no database migration. Fixes findings from an independent post-release security review of the authentication and WebAuthn implementation (issues #73-#81; one finding, #78, was re-evaluated and closed without a code change — see its issue for why). See [Project status](README.md#project-status-feature-complete) and the [roadmap](docs/roadmap.md) for the maintenance-only policy going forward.

### Fixed

- Fixed WebAuthn passkey sign-counter clone detection: an assertion carrying a zero signature counter after a nonzero stored counter is now correctly rejected instead of silently resetting the stored counter and permanently disabling clone detection for that credential (#73).
- Split the combined username-or-IP login throttle into two independently configurable rate-limit policies (`login`, `login_ip`) so failed attempts against one username can no longer exhaust a shared IP's login budget for unrelated users behind the same NAT/VPN/CDN egress (#74).
- Documented that ChitChat's Nginx must terminate client connections directly: a CDN, load balancer, or additional reverse proxy in front silently breaks IP-based login/restoration throttles, the pending-MFA IP pin, and audit-log accuracy (#75).
- Equalized `password_verify` timing between a nonexistent username and a wrong password on login and account-restoration, and added an independent per-IP throttle (`account_restore_ip`) on account restoration, closing a username-enumeration side channel (#76).
- Fixed a `CborDecoder` map-parsing gap where a duplicate-key check could be bypassed by PHP's automatic numeric-string-to-integer array key coercion (#77).
- Rejected control characters (including NUL) in password input, avoiding an unhandled `ValueError`/HTTP 500 from `password_hash()` on a NUL byte (#79).
- Required active privileged step-up authentication on the admin ban, kick, and unban endpoints, matching the existing requirement on role changes and password resets (#80).
- Normalized `WEBAUTHN_ORIGIN` (lowercase scheme/host, default port stripped) so a differently-cased or explicitly-default-ported configuration value can no longer silently break every passkey ceremony, and capped credential ID length at the WebAuthn spec's 1023-byte maximum during registration (#81).

## [2.0.0] - 2026-08-15

Fifth and **final** stable release of the clean ChitChat reconstruction. Adds Web Push notification delivery on top of the stable `v1.3.0` baseline, then declares the project feature-complete: see [Project status](README.md#project-status-feature-complete), the [roadmap](docs/roadmap.md), and the [`v2.0.0` release notes](docs/releases/v2.0.0.md).

### Project status

- ChitChat is now considered feature-complete. Development has officially concluded; the project will only resume work to fix a discovered bug or evaluate a specific, concretely proposed new feature request, not to pursue further open-ended roadmap work.

### Added

- Added Web Push notification delivery: browser push subscriptions, per-category notification preferences (mute for `mentioned`), per-account quiet hours, and a new `bin/dispatch-web-push` periodic operator-scheduled command that sweeps undelivered notifications rather than sending push as a request-time side effect. See [ADR 0006](docs/architecture/0006-web-push.md).
- Added `minishlink/web-push` as this project's first production Composer dependency, for VAPID JWT signing and RFC 8291 payload encryption. Disabled unless `WEB_PUSH_VAPID_PUBLIC_KEY`, `WEB_PUSH_VAPID_PRIVATE_KEY`, and `WEB_PUSH_VAPID_SUBJECT` are all configured, mirroring how WebAuthn stays inert without `WEBAUTHN_RP_ID`/`WEBAUTHN_ORIGIN`.
- Added a "Push notifications" section to the privacy-notifications page: enable/disable push for the current device, mute `@mentions`, per-account quiet hours, and a device list with per-device revocation. Silently hidden if the browser lacks push support or the installation hasn't configured VAPID keys.

### Security and privacy

- Push payloads carry only the same sender/room/title text already considered safe for the in-app notification timeline, never a raw message body.
- `revision_review`, `moderator_message_deleted`, `admin_password_reset`, and `system_policy_changed` pushes are non-mutable — a participant cannot silence those categories short of removing all push subscriptions, matching how they're already non-optional in-app. Only `mentioned` has a per-account mute.
- Push is best-effort and never a delivery guarantee or a source of truth; the existing durable in-app notification timeline remains authoritative.
- Push subscriptions and notification preferences are cleared at the same account-tombstone point durable privacy notifications already are.

### Fixed

- Fixed several CSS custom-property references (`--warning`, `--border-color`, `--muted-text`, `--danger-color`, `--panel-background`, `--code-surface`, `--warning-border`, `--warning-surface`) that pointed at design tokens never defined anywhere in the stylesheet tree, so the affected borders, backgrounds and text colors were silently dropped. Most visibly, the privileged step-up dialog — shown on any page for any sensitive action — could render as a barely visible near-white box; moderation notices, privacy notices, the DM block toggle, the revision-review warning banner, and the Administrator system-status page's dividers and badges lost their intended styling the same way. All affected declarations now reference the actual token set (`--border`, `--muted`, `--danger`, `--surface`, `--bg`) or the newly added `--warning` token.
- Fixed the destructive-retention warning banner on Operational Settings (`.warning-text`) and the direct-message inbox header's action-button row (`.messages-header-actions`), both of which had no matching CSS rule anywhere and rendered as plain, unstyled elements.
- Removed dead CSS (`grid-template-columns` on a `display: flex` rule in `.role-fieldset label`) and aligned `color-scheme` between every page's `<meta>` tag and `app.css` (both now declare `dark` only, matching the fact that no light theme exists).

### Testing

- Added a browser end-to-end journey for message reactions (`zzzzzzzzzzzzz-reactions.spec.js`): aggregation of two participants' reactions onto one pill, idempotent add/remove toggling, and realtime delivery via `message_reaction_changed` on both room and direct messages. Reactions previously had PHPUnit integration coverage only; every other post-`v1.2.0` feature already had a dedicated browser journey.

### Changed

- Replaced the BSD-3-Clause `LICENSE` with BSD-2-Clause (drops the non-endorsement clause) and declared it in `composer.json`.
- Brought README, INSTALL, and every file under `docs/` current with everything shipped since `v1.2.0`: previously undocumented endpoints (`/search.php`, `/moderation.php`, `/notifications.php`, six API route groups, and a new `docs/api/web-push.md` for five previously undocumented Web Push endpoints), three ADRs still marked "Proposed, implementation not started" for features that had already shipped, a `docs/api/README.md` index missing 8 of its 17 entries, and two independently-confirmed contradictions (`message-revisions.md` and `api/message-revision-review.md` both incorrectly claimed revision review never notifies participants — it does).

## [1.3.0] - 2026-08-15

Fourth stable release of the clean ChitChat reconstruction. This release promotes the evaluated `v1.3.0-rc.1`/`v1.3.0-rc.2` feature set — participant search, a moderation queue, and replies/mentions — and adds message reactions on top before stabilizing. Reactions did not go through its own release-candidate evaluation window; it was validated the same way every merge to `main` already is, through full CI (PHPUnit integration tests plus the complete Chromium/Firefox/WebKit browser matrix) on each of its two pull requests.

### Added

- Added authorization-aware PostgreSQL full-text search over current, undeleted room and direct-message bodies, with combined, room-only and direct-only scopes, bounded pagination, privacy-safe POST transport and exact-message deep links.
- Added participant reporting for one specific visible, undeleted room message or incoming direct message, plus an authorization-scoped moderation queue with immutable evidence snapshots, aggregation, assignment and explicit resolution states.
- Added submitted moderation reports to the reporting participant's personal-data export without exposing other reporters, queue assignments or private moderator notes.
- Added durable reply references on room and direct messages, resolved through the same authorization-scoped read path as ordinary history, with a distinct placeholder when the referenced message is unavailable, deleted or expired.
- Added `@username` mentions, plus room-scoped `@room`/`@here` broadcast mentions, resolved and authorized once at send time. Unauthorized or unresolvable tokens render as plain text without notifying anyone.
- Added durable `mentioned` participant notifications, with a human-readable timeline entry and a deep link to the exact message, and a dedicated `RATE_LIMIT_ROOM_BROADCAST_MENTION` policy independent of ordinary room-send throttling.
- Added the account's own sent and received mentions, and submitted moderation reports, to personal-data export, excluding other participants' message bodies.
- Added reply and `@mention` composer support to the room and direct-message browser clients: a reply banner with cancel, a quoted preview of the replied-to message with click-to-scroll, `@mention` autocomplete, and highlighting limited to mentions the server actually resolved and authorized.
- Added reply-target and caption-mention support to room and direct-message attachment uploads, matching ordinary text messages.
- Added message reactions: a small controlled emoji vocabulary (👍 ❤️ 😂 😮 😢 🎉), idempotent add/remove enforced by a database `UNIQUE (message_id, user_id, emoji)` constraint, and a new `message_reaction_changed` realtime event carrying the message's full current reaction state. See [ADR 0005](docs/architecture/0005-reactions.md).
- Added `reactions` to every message-shaped API response (room and direct-message history, send, mutation metadata, attachment uploads), each entry listing the reacting participants by id and username, matching how message authorship is already visible.
- Added a reaction bar to the room and direct-message clients: pills for emoji already in use (click toggles your own reaction) plus an "Add reaction" control for the full vocabulary, updated live via `message_reaction_changed`.

### Security and privacy

- Search enforces room discoverability, membership, invitation, minimum-age and DM-participant authorization inside the query and never joins retained revision bodies; search terms are excluded from URLs, ChitChat audits, rate-limit identifiers, aggregate counters and Prometheus labels.
- Room-scoped moderators see only cases from rooms they currently moderate; global moderation roles may review DM cases but receive only submitted exact-message snapshots rather than surrounding conversation history or attachment bytes. Report bodies, participant details and moderator resolution notes are excluded from moderation audit metadata.
- Reply targets must be in the same room or the same direct-message conversation as the reply; a reply cannot point across rooms or DM threads. This applies equally to attachment uploads.
- Mention authorization is re-checked against current room access and minimum-age eligibility for every candidate, individual or broadcast, and never discloses another participant's message body in the mentioned account's own personal-data export.
- Reacting requires exactly the same authorization as reading the message; there is no new authorization concept. Reacting to an already-deleted message is rejected with `409 message_already_deleted`. Reacting to an existing direct message stays available after a block, matching how reply previews already behave.

### Compatibility

- `v1.3.0` supports an in-place upgrade from stable `v1.2.0`, or promotion of an existing `v1.3.0-rc.1`/`v1.3.0-rc.2` deployment, after PostgreSQL and attachment storage are backed up together.
- The upgrade applies forward-only migrations `0018_message_search.sql`, `0019_moderation_reports.sql`, `0020_replies_mentions.sql` and `0021_reactions.sql` without introducing an external search, queue, cache or moderation service.
- Once these migrations are applied, older ChitChat source must not be pointed at the upgraded database. Rollback requires restoring a matching pre-upgrade database and attachment backup.
- An installation already migrated through `0020_replies_mentions.sql` (i.e. `v1.3.0-rc.2`) needs only `0021_reactions.sql` and a redeployed source tree; no data conversion is required.

### Upgrade notes

Fresh installations should follow `INSTALL.md` and `docs/releases/v1.3.0.md`.

Existing `v1.2.0` installations should:

1. stop or drain application writes;
2. back up PostgreSQL and attachment storage together and verify the backup;
3. deploy `v1.3.0` while preserving `.env` and attachment storage;
4. compare the existing `.env` with `.env.example`;
5. run `composer install --no-dev --classmap-authoritative`;
6. run `composer migrate` once;
7. run `composer maintenance:dry-run` and review the result;
8. verify `/health.php`, `/ready.php`, login, rooms, direct messages, attachments, SSE through the production reverse proxy, system status, participant search, moderation reporting, replies/mentions, and reactions.

Existing `v1.3.0-rc.1`/`v1.3.0-rc.2` installations should create and verify a backup, deploy stable source, change an explicitly pinned `APP_VERSION` to `1.3.0`, run the same Composer, migration, and maintenance commands, and verify representative behavior. `composer migrate` applies only the migrations not already present on that installation.

### Known limitations

- The supported deployment target remains one application server; horizontal scaling and Redis-backed event delivery are not implemented.
- PostgreSQL is the only supported database.
- Direct messages are not end-to-end encrypted.
- No reply/mention/reaction support in administrative DM inspection or revision-review surfaces.
- Maintenance, backup scheduling, retention, alerting, and release-specific manual assistive-technology testing remain operator responsibilities.
- The committed automated accessibility suite is not a substitute for a complete manual WCAG audit.
- No supported in-place upgrade exists from the incomplete legacy `v0.10.25` snapshot.

## [1.3.0-rc.2] - 2026-08-14

Second release candidate for ChitChat v1.3.0, superseding `v1.3.0-rc.1`. This pre-release adds durable replies and `@mention`s (including room-scoped `@room`/`@here` broadcasts) on top of `v1.3.0-rc.1`'s participant search and moderation queue. It is intended for controlled evaluation and upgrade rehearsal before the stable release.

### Added

- Added durable reply references on room and direct messages, resolved through the same authorization-scoped read path as ordinary history, with a distinct placeholder when the referenced message is unavailable, deleted or expired.
- Added `@username` mentions, plus room-scoped `@room`/`@here` broadcast mentions, resolved and authorized once at send time. Unauthorized or unresolvable tokens render as plain text without notifying anyone.
- Added durable `mentioned` participant notifications, with a human-readable timeline entry and a deep link to the exact message, and a dedicated `RATE_LIMIT_ROOM_BROADCAST_MENTION` policy independent of ordinary room-send throttling.
- Added the account's own sent and received mentions to personal-data export, excluding other participants' message bodies.
- Added reply and `@mention` composer support to the room and direct-message browser clients: a reply banner with cancel, a quoted preview of the replied-to message with click-to-scroll, and highlighting limited to mentions the server actually resolved and authorized.
- Added `@mention` autocomplete while composing: room suggestions come from current room membership (plus `@room`/`@here`), direct-message suggestions from the conversation's only possible recipient. A suggestion is a typing convenience only — the server independently re-authorizes every mention at send time regardless of what was suggested or typed.
- Added reply-target and caption-mention support to room and direct-message attachment uploads, matching ordinary text messages.

### Security and privacy

- Reply targets must be in the same room or the same direct-message conversation as the reply; a reply cannot point across rooms or DM threads. This applies equally to attachment uploads.
- Mention authorization is re-checked against current room access and minimum-age eligibility for every candidate, individual or broadcast; a message body's mention count is otherwise unbounded and relies on existing message-length and send rate limits rather than a separate cap.
- Mentions of another participant never disclose that participant's message body in the mentioned account's own personal-data export.
- The mention-search endpoint behind autocomplete is scoped to a room's current membership and re-uses the same history-read authorization boundary as ordinary room access; it is a suggestion source, not an independent authorization surface.

### Compatibility

- `v1.3.0-rc.2` supports an in-place upgrade from stable `v1.2.0`, or from an existing `v1.3.0-rc.1` deployment, after PostgreSQL and attachment storage are backed up together.
- Adds forward-only migration `0020_replies_mentions.sql` on top of `0018_message_search.sql` and `0019_moderation_reports.sql`, without introducing an external notification, queue or search service.
- Once these migrations are applied, older ChitChat source must not be pointed at the upgraded database. Rollback requires restoring a matching pre-upgrade database and attachment backup.
- This is a release candidate: compatible fixes may land before `v1.3.0`, but operators must not assume database or configuration compatibility with later pre-releases without reading their notes.

### Upgrade notes

Fresh installations should follow `INSTALL.md` and the release-candidate evaluation guidance in `docs/releases/v1.3.0-rc.2.md`.

Existing `v1.2.0` installations should:

1. stop or drain application writes;
2. back up PostgreSQL and attachment storage together and verify the backup;
3. deploy `v1.3.0-rc.2` while preserving `.env` and attachment storage;
4. compare the existing `.env` with `.env.example`;
5. run `composer install --no-dev --classmap-authoritative`;
6. run `composer migrate` once;
7. run `composer maintenance:dry-run` and review the result;
8. verify `/health.php`, `/ready.php`, login, rooms, direct messages, attachments, SSE through the production reverse proxy, system status, participant search, moderation reporting, and replies/mentions.

Existing `v1.3.0-rc.1` installations should redeploy source and run `composer migrate` to apply `0020_replies_mentions.sql`; no data conversion is required.

### Known limitations

- The supported deployment target remains one application server; horizontal scaling and Redis-backed event delivery are not implemented.
- PostgreSQL is the only supported database.
- Direct messages are not end-to-end encrypted.
- Maintenance, backup scheduling, retention, alerting, and release-specific manual assistive-technology testing remain operator responsibilities.
- No `@mention` autocomplete for room-broadcast wording beyond the literal `@room`/`@here` keywords, and no reply/mention support in administrative inspection or revision-review surfaces.
- This is a pre-release intended for controlled evaluation rather than an unconditional production recommendation.
- No supported in-place upgrade exists from the incomplete legacy `v0.10.25` snapshot.

## [1.3.0-rc.1] - 2026-08-14

First release candidate for ChitChat v1.3.0. This pre-release adds authorization-aware participant message search and a participant reporting and moderation queue on top of the stable `v1.2.0` baseline. It is intended for controlled evaluation and upgrade rehearsal before the stable release.

### Added

- Added authorization-aware PostgreSQL full-text search over current, undeleted room and direct-message bodies, with combined, room-only and direct-only scopes, bounded pagination, privacy-safe POST transport and exact-message deep links.
- Added participant reporting for one specific visible, undeleted room message or incoming direct message, plus an authorization-scoped moderation queue with immutable evidence snapshots, aggregation, assignment and explicit resolution states.
- Added submitted moderation reports to the reporting participant's personal-data export without exposing other reporters, queue assignments or private moderator notes.

### Security and privacy

- Search enforces room discoverability, membership, invitation, minimum-age and DM-participant authorization inside the query and never joins retained revision bodies.
- Search terms are excluded from URLs, ChitChat audits, rate-limit identifiers, aggregate counters and Prometheus labels.
- Room-scoped moderators see only cases from rooms they currently moderate; global moderation roles may review DM cases but receive only submitted exact-message snapshots rather than surrounding conversation history or attachment bytes.
- Open moderation evidence survives canonical message retention; closed evidence is transactionally linked to the exact closure audit and expires with that audit under configured retention.
- Report bodies, participant details and moderator resolution notes are excluded from moderation audit metadata.

### Compatibility

- `v1.3.0-rc.1` supports an in-place upgrade from stable `v1.2.0` after PostgreSQL and attachment storage are backed up together.
- The upgrade applies forward-only migrations `0018_message_search.sql` and `0019_moderation_reports.sql` without introducing an external search, queue, cache or moderation service.
- Once these migrations are applied, older ChitChat source must not be pointed at the upgraded database. Rollback requires restoring a matching pre-upgrade database and attachment backup.
- This is a release candidate: compatible fixes may land before `v1.3.0`, but operators must not assume database or configuration compatibility with later pre-releases without reading their notes.

### Upgrade notes

Fresh installations should follow `INSTALL.md` and the release-candidate evaluation guidance in `docs/releases/v1.3.0-rc.1.md`.

Existing `v1.2.0` installations should:

1. stop or drain application writes;
2. back up PostgreSQL and attachment storage together and verify the backup;
3. deploy `v1.3.0-rc.1` while preserving `.env` and attachment storage;
4. compare the existing `.env` with `.env.example`;
5. run `composer install --no-dev --classmap-authoritative`;
6. run `composer migrate` once;
7. run `composer maintenance:dry-run` and review the result;
8. verify `/health.php`, `/ready.php`, login, rooms, direct messages, attachments, SSE through the production reverse proxy, system status, participant search, and moderation reporting.

### Known limitations

- The supported deployment target remains one application server; horizontal scaling and Redis-backed event delivery are not implemented.
- PostgreSQL is the only supported database.
- Direct messages are not end-to-end encrypted.
- Maintenance, backup scheduling, retention, alerting, and release-specific manual assistive-technology testing remain operator responsibilities.
- This is a pre-release intended for controlled evaluation rather than an unconditional production recommendation.
- No supported in-place upgrade exists from the incomplete legacy `v0.10.25` snapshot.

## [1.2.0] - 2026-07-18

Third stable release of the clean ChitChat reconstruction. This release promotes the `v1.2.0-rc.1` feature set after controlled evaluation completed without a reported defect. It adds deployment-configurable throttling, supported backup and restore tooling, account closure and restoration, passkey multi-factor authentication, participant-facing privacy notifications, and deeper accessibility and visual-regression coverage.

### Stabilized since 1.2.0-rc.1

- No application defect was reported during the release-candidate evaluation period.
- No database migration, runtime behavior, API contract, privacy policy, retention rule, production dependency, or deployment configuration requirement changed after the release candidate.
- Stabilized the WebKit structural-accessibility test by waiting for the asynchronous MFA account summary before enumerating visible account controls; this is a test-only timing fix.
- Updated version declarations, tests, repository status, changelog, and release metadata for stable `v1.2.0`.

### Added

- Added bounded named rate-limit policies and aggregate privacy-preserving counters for authentication, account, messaging, upload, invitation, search, inspection, revision-review, restoration, and MFA paths.
- Added supported manifest-bound PostgreSQL-plus-attachment backup, verification, safe staged restore, and dedicated backup-rehearsal automation.
- Added step-up-protected account closure, a 14-day cooling-off and restoration flow, maintenance-driven profile tombstoning, and final-Super-Administrator protection.
- Added optional password-first WebAuthn MFA with multiple passkeys, ten one-time recovery codes, MFA-aware login/step-up/restoration, and enforceable administrative-MFA policy.
- Added durable participant-facing privacy notifications for revision review, moderator deletion, administrative password reset, and material installation-policy changes.
- Added pinned axe-core, reflow, forced-colors, reduced-motion, screenshot-regression, and explicit human assistive-technology review procedures.

### Security and privacy

- Rate-limit configuration remains deployment-only and aggregate counters contain only fixed policy names and coarse totals.
- Backup manifests contain no database password; publication requires self-verification, and restore rejects unsafe archives and accidental production replacement.
- Closure destroys private credentials and profile identifiers at finalization while preserving shared retained conversation history and immutable evidence according to policy.
- MFA-enabled accounts cannot establish an authenticated session or privileged step-up from a password alone; recovery-code plaintext is revealed only on creation and each code is consumed atomically once.
- Selected participant notifications commit atomically with their append-only audit source and exclude restricted bodies, reasons, usernames, IP addresses, credentials, passkey data, and recovery material.
- Automated accessibility results remain separate from release-specific manual NVDA and VoiceOver sign-off.

### Compatibility

- `v1.2.0` supports an in-place upgrade from stable `v1.1.0` after PostgreSQL and attachment storage are backed up together.
- The upgrade applies forward-only migrations `0014_rate_limit_observability.sql`, `0015_account_closure.sql`, `0016_mfa_passkeys.sql`, and `0017_privacy_notifications.sql`.
- An installation already migrated for `v1.2.0-rc.1` requires no additional database migration, data conversion, runtime dependency, or configuration redesign.
- Once migrations `0014`–`0017` are applied, older ChitChat source must not be pointed at the upgraded database. Rollback requires restoring a matching pre-upgrade database and attachment backup.
- Passkeys remain disabled unless both `WEBAUTHN_RP_ID` and `WEBAUTHN_ORIGIN` are configured. Production WebAuthn origins require HTTPS; the PHP OpenSSL extension is required when passkeys are enabled.
- Existing password-only installations retain password login and password step-up behavior while WebAuthn remains unconfigured.
- No external identity service, queue, Redis deployment, or other new production runtime service is required. Axe-core and screenshot comparison are development-only npm dependencies.

### Upgrade notes

Fresh installations should follow `INSTALL.md` and `docs/releases/v1.2.0.md`.

Existing `v1.1.0` installations should:

1. stop or drain application writes;
2. back up PostgreSQL and attachment storage together and verify the backup;
3. deploy `v1.2.0` while preserving `.env` and attachment storage;
4. compare the existing `.env` with `.env.example`, keeping WebAuthn disabled unless a durable HTTPS RP ID and origin have been chosen;
5. run `composer install --no-dev --classmap-authoritative`;
6. run `composer migrate` once;
7. run `composer maintenance:dry-run` and review the result;
8. verify `/health.php`, `/ready.php`, login, rooms, direct messages, attachments, SSE through the production reverse proxy, system status, account closure/restoration, backup verification, privacy notifications, and any enabled passkey flow.

Existing `v1.2.0-rc.1` installations should create and verify a backup, deploy stable source, change an explicitly pinned `APP_VERSION` to `1.2.0`, run the same Composer, migration, and maintenance commands, and verify representative behavior. `composer migrate` should find no new stable-release migration.

### Known limitations

- The supported deployment target remains one application server; horizontal scaling and Redis-backed event delivery are not implemented.
- PostgreSQL is the only supported database.
- Direct messages are not end-to-end encrypted.
- Maintenance, backup scheduling, retention, alerting, and release-specific manual assistive-technology testing remain operator responsibilities.
- The committed automated accessibility suite is not a substitute for a complete manual WCAG audit.
- No supported in-place upgrade exists from the incomplete legacy `v0.10.25` snapshot.

## [1.2.0-rc.1] - 2026-07-18

First release candidate for ChitChat v1.2.0. This pre-release adds deployment-configurable throttling, supported backup and restore tooling, account closure and restoration, passkey multi-factor authentication, participant-facing privacy notifications, and deeper accessibility and visual-regression coverage. It is intended for controlled evaluation and upgrade rehearsal before the stable release.

### Added

- Added bounded named rate-limit policies for authentication, account, messaging, upload, invitation, search, inspection, revision-review, restoration, and MFA paths, configured through deployment environment variables.
- Added aggregate privacy-preserving allowed/rejected rate-limit counters to Administrator system status and Prometheus without account, IP, room, message, search-term, or request-body identifiers.
- Added supported `chitchat-backup`, `chitchat-verify-backup`, and `chitchat-restore` commands with a versioned manifest binding PostgreSQL and attachment storage by exact size and SHA-256 checksum.
- Added safe staged restore into new targets by default, explicit destructive-replacement flags, attachment archive traversal/link/special-file rejection, and a dedicated backup-rehearsal CI gate.
- Added step-up-protected account closure with immediate session invalidation, global-role revocation, a fixed 14-day cooling-off period, independently throttled credential-based restoration, and maintenance-driven irreversible tombstoning.
- Added optional password-first WebAuthn multi-factor authentication with multiple labelled ES256 or RS256 passkeys, ten one-time recovery codes, account credential management, and passkey or recovery-code completion for login, privileged step-up, and restoration.
- Added optional Super-Administrator enforcement of passkey MFA for all global administrative roles, with transactional activation checks and a PostgreSQL role-assignment invariant.
- Added durable participant-facing privacy notifications for administrative revision review, moderator room-message deletion, administrative password reset, and material installation-policy changes.
- Added a paginated signed-in notification center, account-scoped individual and bulk read state, and a capped unread badge.
- Added pinned axe-core WCAG A/AA analysis for core signed-out and signed-in surfaces, Chromium reflow checks at 640 and 320 CSS pixels, forced-colors and reduced-motion checks, and targeted pinned-Chromium/Linux screenshot regression for stable authentication and account layouts.
- Added explicit manual NVDA, VoiceOver, keyboard-only, browser-zoom, Windows contrast-theme, and reduced-motion review procedures with versioned result recording.

### Security and privacy

- Rate-limit configuration remains deployment-only so a compromised browser administration session cannot weaken anti-abuse controls; aggregate counters use only fixed policy names and coarse totals.
- Backup manifests contain no database password, backup sets publish only after self-verification, and restore refuses unsafe archives, public-root overlap, and configured production targets without explicit acknowledgement.
- Closure preserves shared room and direct-message history, immutable revisions, attachment evidence, membership and ownership attribution, bans, and audits according to retention policy while destroying private credentials and profile identifiers at finalization.
- A correct password for an MFA-enabled account creates only a short-lived pending context and does not establish an authenticated session or successful login until a passkey or unused recovery code succeeds.
- Recovery-code plaintext is returned only when a set is created or replaced; PostgreSQL stores SHA-256 hashes of 96-bit random values and consumes codes atomically once.
- Selected privacy notifications are derived from append-only audit records inside the same PostgreSQL transaction and contain only a fixed event kind, recipient, nullable audit reference, bounded structural context, and read timestamps.
- Notification context excludes message and revision bodies, administrator or moderation reasons, usernames, IP addresses, credentials, session state, passkey data, and recovery material.
- Automated accessibility results remain separate from release-specific manual assistive-technology sign-off; green axe, emulation, and screenshot checks do not claim completed NVDA or VoiceOver validation.

### Compatibility

- `v1.2.0-rc.1` supports an in-place upgrade from stable `v1.1.0` after PostgreSQL and attachment storage are backed up together.
- The upgrade applies forward-only migrations `0014_rate_limit_observability.sql`, `0015_account_closure.sql`, `0016_mfa_passkeys.sql`, and `0017_privacy_notifications.sql`.
- Once these migrations are applied, older ChitChat source must not be pointed at the upgraded database. Rollback requires restoring a matching pre-upgrade database and attachment backup.
- Passkeys remain disabled unless both `WEBAUTHN_RP_ID` and `WEBAUTHN_ORIGIN` are configured. Production WebAuthn origins require HTTPS; the PHP OpenSSL extension is required when passkeys are enabled.
- Existing password-only installations retain password login and password step-up behavior while WebAuthn remains unconfigured.
- No external identity service, queue, Redis deployment, or other new production runtime service is required. Axe-core and screenshot comparison are development-only npm dependencies.
- This is a release candidate: compatible fixes may land before `v1.2.0`, but operators must not assume database or configuration compatibility with later pre-releases without reading their notes.

### Upgrade notes

Fresh installations should follow `INSTALL.md` and the release-candidate evaluation guidance in `docs/releases/v1.2.0-rc.1.md`.

Existing `v1.1.0` installations should:

1. stop or drain application writes;
2. back up PostgreSQL and attachment storage together and verify the backup;
3. deploy `v1.2.0-rc.1` while preserving `.env` and attachment storage;
4. compare the existing `.env` with `.env.example`, keeping WebAuthn disabled unless a durable HTTPS RP ID and origin have been chosen;
5. run `composer install --no-dev --classmap-authoritative`;
6. run `composer migrate` once;
7. run `composer maintenance:dry-run` and review the result;
8. verify `/health.php`, `/ready.php`, login, rooms, direct messages, attachments, SSE through the production reverse proxy, system status, account closure/restoration, backup verification, privacy notifications, and any enabled passkey flow.

### Known limitations

- The supported deployment target remains one application server; horizontal scaling and Redis-backed event delivery are not implemented.
- PostgreSQL is the only supported database.
- Direct messages are not end-to-end encrypted.
- Maintenance, backup scheduling, retention, alerting, and release-specific manual assistive-technology testing remain operator responsibilities.
- The committed automated accessibility suite is not a substitute for a complete manual WCAG audit.
- This is a pre-release intended for controlled evaluation rather than an unconditional production recommendation.
- No supported in-place upgrade exists from the incomplete legacy `v0.10.25` snapshot.

## [1.1.0] - 2026-07-17

Second stable release of the clean ChitChat reconstruction. This release adds direct-message controls and attachments, message editing and revision history, stronger administrative authentication and privacy boundaries, operational observability, personal-data export, WebKit validation, and accessibility hardening.

### Added

- Added user-controlled direct-message blocking and unblocking from the conversation header.
- Added authenticated block-status, block, and unblock API endpoints.
- Added integration and Chromium/Firefox journey coverage for blocked sends, retained history, and resumed messaging after unblock.
- Added direct-message file uploads with optional captions, opaque storage, shared MIME and size policy, SHA-256 metadata, safe image previews, and participant-only downloads.
- Added bounded attachment metadata enrichment for visible direct-message history without changing the canonical DM/SSE payload shape.
- Added PostgreSQL/filesystem and Chromium/Firefox coverage for multipart DM uploads, exact-byte downloads, outsider denial, and retention cleanup.
- Added author editing and delete-for-everyone controls for room and direct messages, including attachment captions.
- Added immutable database-triggered revision ledgers for room and direct-message edits and deletions.
- Added bounded mutation metadata endpoints, edited markers, realtime cross-session refresh, and author/moderator deletion placeholders.
- Added PostgreSQL/filesystem and Chromium/Firefox coverage for authorship enforcement, block-aware editing, deletion, revision history, and attachment revocation.
- Added separately configurable administrative review of retained room and direct-message revision chains.
- Added an exact-message-ID, reason-required review endpoint and browser surface that expose only messages with retained revisions rather than providing user, room, conversation, date, or body search.
- Added integration and Chromium/Firefox coverage for revision-chain rendering, independent role authorization, reason validation, and content-free audit metadata.
- Added an Administrator system-status page backed by aggregate PostgreSQL, attachment-storage, realtime, security-ledger, and maintenance measurements.
- Added a disabled-by-default Prometheus text endpoint protected by a configurable bearer token.
- Added leased SSE-connection accounting and persistent maintenance invocation records for success, warning, failure, duration, and result reporting.
- Added ready-to-adapt hardened `systemd` service/timer units and observability operating documentation.
- Added unit, PostgreSQL integration, and Chromium/Firefox coverage for status authorization, Prometheus encoding, maintenance freshness, and SSE lease lifecycle.
- Added short-lived current-password step-up authentication for DM inspection, revision review, global role replacement, administrator password resets, and operational-policy updates.
- Added session disclosure of step-up status, a shared accessible browser password dialog, and one-time automatic retry of protected JSON POST requests after successful verification.
- Added database-backed step-up attempt limiting plus separate success and failure audit records.
- Added unit, PostgreSQL integration, and Chromium/Firefox coverage for failed verification, successful elevation, session-version binding, expiry, rate limiting, and reuse during the active window.
- Added a signed-in account page with a step-up-protected JSON export of retained profile, room, direct-message, security-history, and actor-audit data.
- Added repeatable-read export snapshots, versioned export metadata, per-account export throttling, and successful-generation audits containing aggregate counts only.
- Added PostgreSQL integration and Chromium/Firefox coverage for export scope, download behavior, revision ownership, block-direction privacy, and secret/storage-key exclusion.
- Added the complete browser release journey as an independent WebKit CI gate alongside Chromium and Firefox.
- Added dependency-free browser accessibility checks for landmarks, headings, unique IDs, labelled controls, named interactive elements and dialogs, keyboard-operated authentication tabs, and visible focus indicators.
- Added explicit authentication-tab panel relationships, roving tab focus, keyboard navigation, a named room dialog, live connection-status semantics, and high-visibility focus styling on the core user surfaces.

### Security and privacy

- A block in either direction prevents new messages and file uploads in both directions while preserving existing retained history.
- Public relationship state exposes whether the requesting user set a block and only a generic messaging-availability flag; it does not expose a separate `blocked_by_other` field.
- Send, upload, block, and unblock operations serialize on a PostgreSQL advisory lock for the user pair, preventing a completed block from being bypassed by a concurrent message or attachment.
- DM attachment metadata and bytes are returned only to the sender or recipient; unauthorized requests use the same not-found response as an unknown attachment.
- Administrative text-history inspection does not silently grant attachment-binary download rights.
- Direct-message retention removes associated attachment metadata and files in the same maintenance run, while orphan detection treats room and DM keys as one shared storage namespace.
- Only an undeleted message's author may edit or delete it; room moderator deletion remains a separate audited action.
- Direct-message editing is disabled while either participant has blocked the other, preventing an edit from becoming a post-block delivery channel; sender deletion remains available.
- User-deleted attachments become inaccessible immediately while their binary and immutable revision evidence remain until configured cleanup.
- Revision bodies are not exposed through participant mutation endpoints or duplicated into ordinary mutation audit metadata.
- Revision review is disabled by default, has an authorization policy independent from DM inspection and moderation roles, requires a fresh 10-500 character reason, and audits every successful access before returning historical bodies.
- Successful review audits record the actor, IP, exact message context, reason, and returned revision IDs and actions without copying historical bodies into audit JSON.
- Messages without retained revisions cannot be opened through the review workflow, limiting it to its stated historical-content purpose.
- ChitChat does not notify participants when a revision review occurs; the administrative interface and operating documentation make that limitation and the operator's disclosure responsibility explicit.
- Metrics remain unavailable while no bearer token is configured and expose aggregate operational values rather than usernames, message content, attachment names, IP addresses, credentials, or filesystem paths.
- Privileged elevation is bound to the current user and session version, expires after a configurable 60-3600 second window, and is cleared by login rotation, logout, password or session-version changes, bans, and other authentication invalidation.
- Coarse role and feature-policy checks occur before step-up, so unauthorized accounts are denied without receiving a password prompt.
- Successful and failed step-up audits contain method and timing policy only; passwords are never written to audit metadata.
- Password step-up is recent reauthentication rather than multi-factor authentication and does not replace roles, CSRF, required reasons, per-action audits, or target-specific authorization.
- Personal-data exports exclude credentials, session and step-up state, attachment bytes and storage keys, other users' incoming block state, and hidden revisions for messages authored by somebody else.
- Successful export audits are created after the exported activity snapshot and contain only the format version and aggregate item counts, avoiding recursive inclusion and content duplication.

### Compatibility

- `v1.1.0` supports an in-place upgrade from stable `v1.0.0` after PostgreSQL and attachment storage are backed up together.
- The upgrade applies forward-only migrations `0010_direct_message_blocks.sql`, `0011_direct_message_attachments.sql`, `0012_message_mutations.sql`, and `0013_operational_observability.sql`.
- Once these migrations are applied, older ChitChat code must not be pointed at the upgraded database. Rollback requires restoring a matching pre-upgrade database and attachment backup.
- No new runtime package or external service is required for the supported single-server deployment.

### Upgrade notes

Fresh installations should follow `INSTALL.md`.

Existing `v1.0.0` installations should:

1. stop or drain application writes;
2. back up PostgreSQL and attachment storage together;
3. deploy `v1.1.0` while preserving `.env` and attachment storage;
4. run `composer install --no-dev --classmap-authoritative`;
5. run `composer migrate` once;
6. run `composer maintenance:dry-run` and review the result;
7. verify `/health.php`, `/ready.php`, login, room and direct-message history, attachment access, SSE through the production reverse proxy, account export, and system status.

### Known limitations

- Initial deployment target remains one application server; horizontal scaling and Redis-backed delivery are not implemented.
- PostgreSQL is the only supported database.
- Direct messages are not end-to-end encrypted.
- Revision review does not automatically notify affected participants.
- Browser accessibility checks are regression smoke tests rather than a complete manual WCAG audit or visual-regression suite.
- Maintenance scheduling and monitoring remain operator responsibilities.
- Account closure, multi-factor authentication, configurable per-limit throttles, and richer compliance/reporting workflows are not included.
- No supported in-place upgrade exists from the incomplete legacy `v0.10.25` snapshot.

## [1.0.0] - 2026-07-17

First stable release of the clean ChitChat reconstruction.

### Stabilized since 1.0.0-rc.1

- Added the complete two-session browser journey as an independent Firefox gate alongside Chromium.
- Added installation testing from the published `v1.0.0-rc.1` source archive using production Composer dependencies.
- Added automated PostgreSQL and attachment backup verification, restore under new names, and forward migration from the release candidate.
- Added verification that restored accounts, room history, direct-message history, and exact attachment bytes remain usable through current source.
- Added a real Nginx and PHP-FPM deployment gate that authenticates, opens SSE, sends a room message concurrently, and requires the event to arrive before the stream closes.
- Added tested Nginx/PHP-FPM, browser-matrix, and release-rehearsal operating documentation.
- Corrected the reverse-proxy test harness to use Ubuntu-supported PHP-FPM meta-packages and dynamically locate the installed FPM binary.

### Compatibility

- No database migration, API, retention-policy, or application-feature change was introduced between `v1.0.0-rc.1` and `v1.0.0`.
- A `v1.0.0-rc.1` installation may be upgraded in place after backing up PostgreSQL and attachment storage together, deploying stable source, running `composer install --no-dev --classmap-authoritative`, and running `composer migrate`.
- The automated release rehearsal proves the published RC archive can be installed, backed up, restored, and advanced to stable source without losing seeded user, room, attachment, or direct-message data.

### Security and privacy defaults

- Direct messages are not end-to-end encrypted.
- Administrative DM inspection is enabled for Super-Administrators by default and every successful page access is audited.
- Room messages, direct messages, and audit entries are retained permanently until a Super-Administrator configures a nonzero retention period and maintenance runs.
- Attachment downloads always re-evaluate current room and minimum-age authorization.
- Only `public/` may be exposed by the web server; attachment storage and `.env` must remain outside it.

### Known limitations

- Initial deployment target is one application server; horizontal scaling and Redis-backed delivery are not implemented.
- PostgreSQL is the only supported database.
- Direct messages are text-only and do not support attachments, blocking, editing, or user deletion.
- Room messages cannot be edited; moderator deletion is a soft-delete action.
- Browser end-to-end coverage targets Chromium and Firefox, not WebKit, and is a release journey rather than visual-regression coverage.
- Retention cleanup requires an operator-scheduled maintenance command.
- No supported in-place upgrade exists from the incomplete legacy `v0.10.25` snapshot.

### Upgrade notes

Fresh installations should follow `INSTALL.md`.

Existing `v1.0.0-rc.1` installations should:

1. back up PostgreSQL and attachment storage together;
2. deploy the stable source while preserving `.env` and attachment storage;
3. run `composer install --no-dev --classmap-authoritative` for production or `composer install` for development;
4. run `composer migrate` once;
5. verify attachment-directory ownership, `/health.php`, and `/ready.php`;
6. run `composer maintenance:dry-run`;
7. test login, a room message, an attachment download, a direct message, and SSE through the production reverse proxy.
