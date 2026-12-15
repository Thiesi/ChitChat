# Operational settings API

Both endpoints require an authenticated Super-Administrator. Ordinary Administrators are deliberately excluded because these settings can disable account creation or permanently delete retained content.

Reading settings requires ordinary Super-Administrator authentication. Updating them additionally requires active privileged step-up authentication; see `docs/api/authentication.md`.

## Read settings

```text
GET /api/v1/admin/settings/get.php
```

Response:

```json
{
  "settings": {
    "registration_enabled": true,
    "mfa_required_for_admin_roles": false,
    "room_message_retention_days": 0,
    "direct_message_retention_days": 0,
    "audit_retention_days": 0,
    "deleted_attachment_retention_days": 30,
    "orphan_attachment_grace_hours": 24,
    "realtime_event_retention_hours": 168,
    "login_attempt_retention_days": 30,
    "deleted_room_grace_days": 30,
    "guest_access_enabled": false,
    "username_reservation_days": 365,
    "backup_max_age_hours": 26,
    "maintenance_max_age_hours": 26,
    "maintenance_max_age_source": "environment",
    "android_app_promotion": false,
    "android_app_available": false,
    "uploads_need_trust": false,
    "search_engines": "keep_out",
    "search_engine_extra_paths": [],
    "search_engines_index_available": true,
    "updated_at": "2026-07-17 00:00:00+00"
  }
}
```

A retention value of `0` means permanent retention. The grace and operational-ledger values must be positive. `deleted_room_grace_days` is how long a deleted room stays restorable before maintenance removes it permanently; `0` keeps deleted rooms until they are restored. `guest_access_enabled` lets visitors look around without an account, in rooms that allow guests (see [Guest access](guest-access.md)). `username_reservation_days` (0–3650) is how long a username a moderator removed stays unclaimable after the account chose its new one; it is always held while the change is pending, and `0` releases it as soon as the new name is chosen (see [Required username changes](username-change.md)). `backup_max_age_hours` (0–720, default 26) is how old the newest recorded successful backup may be before System status and `/metrics.php` report backups as overdue; `0` turns backup tracking off (see [Backup freshness](../operations/observability.md#backup-freshness)). `maintenance_max_age_hours` (1–720) is how old the newest successful destructive maintenance run may be before it is reported as overdue (#312). The response gives the effective value, with `maintenance_max_age_source`: `"setting"` once a value has been saved here, or `"environment"` while the `MAINTENANCE_MAX_AGE_HOURS` fallback default (26 when unset) applies.

`android_app_promotion` is whether to point members to ChitChat for Android, the generic app on Google Play (#417). It defaults to `false`. When it's on, the sign-in page and the You list show the app, and session.php's [`android_app`](session.md#chitchat-for-android) carries the store link, a link that opens an installed app with this server prefilled, and the server's address. `android_app_available` is read-only. It says whether this release knows the app's Play listing, and it is `false` until a later release adds it. Until then `android_app_promotion` can't be switched on (see below), and nothing is shown even if it's `true`.

`uploads_need_trust` (#496), off by default: while it's on, only trusted accounts may upload attachments or a profile picture. It is optional on update, and leaving it out keeps it as it is. Switching it on keeps everyone who has an account at that moment able to upload. See [upload trust](upload-trust.md).

`search_engines` (#504) is whether search engines may index the public pages: `"index"`, `"keep_out"`, or `null` while nobody has chosen. New installations start with `"keep_out"`. Installations from before the setting start with `null`, which keeps their public pages as they were. `search_engine_extra_paths` lists up to 10 same-origin paths that the web server serves beside ChitChat, for the sitemap. `search_engines_index_available` is read-only: whether `APP_ORIGIN` is set, which `"index"` needs. Both fields are optional on update, and leaving one out keeps it as it is. `search_engines` can't be set back to `null`. See [Search engines](../operations/search-engines.md).

## Update settings

```text
POST /api/v1/admin/settings/update.php
Content-Type: application/json
X-CSRF-Token: <session token>
```

Requires active privileged step-up. Without recent verification the endpoint returns HTTP 403 with `step_up_required`; no setting or audit record is changed. The bundled browser asks for the current password and retries the update once after successful verification.

The request must include every field returned above except `updated_at`; `deleted_room_grace_days`, `guest_access_enabled`, `username_reservation_days`, `backup_max_age_hours`, `maintenance_max_age_hours` and `android_app_promotion` are optional and left unchanged when omitted. `android_app_available` is read-only. `maintenance_max_age_hours: null` clears the saved value, so the `MAINTENANCE_MAX_AGE_HOURS` fallback default applies again. `maintenance_max_age_source` is read-only. **Send `maintenance_max_age_hours` only when the administrator changed it.** Posting back the value you loaded while `maintenance_max_age_source` is `"environment"` would save the fallback as a fixed setting, so later changes to `MAINTENANCE_MAX_AGE_HOURS` would no longer apply. Switching `guest_access_enabled` off ends every guest session at once:

```json
{
  "registration_enabled": false,
  "mfa_required_for_admin_roles": false,
  "room_message_retention_days": 90,
  "direct_message_retention_days": 180,
  "audit_retention_days": 365,
  "deleted_attachment_retention_days": 30,
  "orphan_attachment_grace_hours": 24,
  "realtime_event_retention_hours": 168,
  "login_attempt_retention_days": 30
}
```

The response returns the complete updated settings object. The old and new snapshots are written to the audit log in the same transaction. The earlier step-up success has its own authentication audit record; it does not replace the settings-change audit.

Setting `mfa_required_for_admin_roles` from `false` to `true` additionally requires every currently active `super_admin`, `admin`, `chat_admin`, and `global_moderator` account to already have passkey MFA enrolled and at least one unused recovery code. If any qualifying account is missing either, the request is rejected with `409 administrators_missing_mfa` and the count of accounts still missing enrollment, before any setting changes or audit record is written. Turning the policy back off has no such precondition.

Setting `search_engines` to `"index"` without `APP_ORIGIN` is rejected with `422 app_origin_required`. Any other value than `"index"` or `"keep_out"`, and an additional path that isn't a same-origin path (see [Search engines](../operations/search-engines.md#additional-public-pages)), are rejected with `422 validation_error`. A rejected request changes nothing and writes no audit record.

Setting `android_app_promotion` to `true` while `android_app_available` is `false` is rejected with `409 android_app_unavailable`, before any setting changes or audit record is written. Setting it to `false` is always allowed.

Changing settings does not immediately delete data. The operator must run `php bin/maintenance-cleanup`; see `docs/operations/maintenance.md`.

## Maintenance lockdown

```text
GET  /api/v1/admin/settings/lockdown/get.php
POST /api/v1/admin/settings/lockdown/update.php
```

Both require a Super-Administrator; the update also requires active privileged step-up. While lockdown is on:

- nobody can sign in except Super-Administrators, who can always sign in so they can switch it off again. Password sign-in, passkey and recovery-code completion, and account restoration all return `503 maintenance_lockdown` with the configured message;
- registration is closed (`503 maintenance_lockdown`), and `GET /api/v1/session.php` reports `registration_enabled: false`;
- `GET /api/v1/session.php` includes `lockdown: {"enabled": true, "message": "…"}` for everyone, signed in or not, so the sign-in page and the chat can show the message;
- accounts that are already signed in keep working, unless the Super-Administrator chose to sign them out.

```json
{"enabled": true, "message": "Database upgrade until 22:30.", "sign_out_others": false}
```

`message` is optional (at most 500 characters; `null` uses a default text). `sign_out_others: true`, only meaningful when switching on, ends every session except Super-Administrators' at once: open tabs get a `forced_logout` event (`action: "maintenance_lockdown"`) showing the message. Switching lockdown on or off sends a `global_broadcast` with a `lockdown` object, so open chat tabs show or hide the banner immediately. Changes are audited as `system.lockdown_enabled` or `system.lockdown_disabled`. The response is the status (`enabled`, `message`, `custom_message`, `since`) plus `signed_out`, the number of accounts signed out.

## Application name

```text
GET  /api/v1/admin/settings/application-name/get.php
POST /api/v1/admin/settings/application-name/update.php
```

Both require a Super-Administrator; the update also requires active privileged step-up. The name is an optional override of the `APP_NAME` server default:

```json
{ "application_name": "Harbor Chat" }
```

`null` removes the override. **Omitted, the name is unchanged** (#429), so a request may change only `show_platform_line`. Names are trimmed and must contain 1–64 characters with no control characters. Both endpoints return `{"application_name": {"override": …, "default": …, "effective": …, "show_platform_line": true}}`. Changes are audited as `system.application_name_updated` without notifying every account.

`show_platform_line` (#429) is whether the signed-out pages' lockup says "on ChitChat" under the name. The line only ever appears when the effective name isn't ChitChat, and it is shown by default. The update request may include `"show_platform_line": false` (or `true`); omitted, it stays as it is. Anything other than a boolean is `400 validation_error`. A change is audited separately as `system.platform_line_updated` with `old` and `new`. It is not in the public session data.

The effective name appears in page titles and headings (and the `<meta name="application-name">` tag that scripts read), passkey prompts, push notifications, personal-data exports, backup manifests, and the system-status page. `/health.php` and the metrics authentication realm report `APP_NAME`, because they must not depend on the database. Machine identifiers such as the `chitchat-backup` and `chitchat-personal-data-export` format names never change.

## Sign-in decoration

```text
GET  /api/v1/admin/settings/sign-in-decoration/get.php
POST /api/v1/admin/settings/sign-in-decoration/update.php
```

Both require a Super-Administrator; the update also requires the current `X-CSRF-Token` and active privileged step-up (without it: `403 step_up_required`, and nothing changes). It chooses, by hand, which seasonal decoration the signed-out sign-in screen shows. There are no date windows, because hemispheres and calendars differ.

```json
{ "sign_in_decoration": "winter" }
```

The value is `off`, `winter`, `spring` or `celebration`; anything else is `400 validation_error`. Both endpoints return `{"sign_in_decoration": {"value": "winter", "options": ["off", "winter", "spring", "celebration"]}}`, with `options` in the order a select offers them. A change is audited as `system.sign_in_decoration_updated` with `old` and `new`; saving the current value again is a successful no-op without an audit entry. No account is notified. `session.php` publishes the choice as `sign_in_decoration` (see [Session bootstrap](session.md)).

## Sign-in description

```text
GET  /api/v1/admin/settings/sign-in-description/get.php
POST /api/v1/admin/settings/sign-in-description/update.php
```

Both require a Super-Administrator; the update also requires the current `X-CSRF-Token` and active privileged step-up, as for the application name (#429). It sets a short public description of the installation that the sign-in page shows signed-out visitors, rendered by the server into the page's first HTML.

```json
{ "text": "Who runs this and what it is for.\n\nA second paragraph.", "lang": "en" }
```

- Both fields are optional, and **omitted means unchanged**: `{"lang": "de"}` alone keeps the text, and `{"text": "…"}` alone keeps the language.
- `text` is plain text, never Markdown or HTML: it is always escaped, and links are not made clickable. An explicit `null`, or text that is empty after trimming, removes the description.
- The server stores what the administrator typed with `\r\n` (and a lone `\r`) normalised to `\n` and surrounding spaces, tabs and line breaks trimmed. After that it must be valid UTF-8, at most **1000 characters** (Unicode code points, not bytes) and contain no control characters other than line breaks and tabs; otherwise `400 validation_error`.
- `lang` is the text's language, `"de"` or `"en"` (`"en"` until one is saved). Anything else is `400 validation_error`.

Both endpoints return `{"sign_in_description": {"text": … or null, "lang": "en", "maximum_length": 1000}}`. A change is audited as `system.sign_in_description_updated` with the old and new lengths and languages, never the text; saving the same text and language again is a successful no-op without an audit entry. No account is notified. `session.php` publishes it as `sign_in_description` and `sign_in_description_lang` (see [Session bootstrap](session.md#sign-in-description)).

## Accessibility feedback

```text
GET  /api/v1/admin/settings/accessibility-feedback/get.php
POST /api/v1/admin/settings/accessibility-feedback/update.php
```

Both require a Super-Administrator; the update also requires the current `X-CSRF-Token` and active privileged step-up (without it: `403 step_up_required`, and nothing changes). It sets where the apps' "Report an accessibility problem" link leads (#219).

```json
{ "enabled": true, "url": "mailto:access@example.org" }
```

Both fields are required.

- `enabled: false` hides the link everywhere. A saved `url` is kept, so switching the link back on restores it.
- `url: null` (the default) means the ChitChat project's issue form, `https://github.com/Thiesi/ChitChat/issues/new?template=accessibility.yml`.
- Otherwise `url` is the operator's own page or mailbox, and must be:
  - `https://` followed by a host, with no user name or password; or
  - `mailto:` followed by one valid e-mail address, optionally with `?subject=…` and similar;
  - lower-case scheme, printable ASCII only (no spaces, control or non-ASCII characters), at most 2,048 characters.

  Anything else, including `http:`, `javascript:`, `data:` or a bare host, is `400 validation_error`. The database enforces the scheme, the character set and the length as well.

Both endpoints return:

```json
{
  "accessibility_feedback": {
    "enabled": true,
    "url": null,
    "default_url": "https://github.com/Thiesi/ChitChat/issues/new?template=accessibility.yml",
    "effective_url": "https://github.com/Thiesi/ChitChat/issues/new?template=accessibility.yml"
  }
}
```

`effective_url` is what the apps show, or `null` when the link is off. A change is audited as `system.accessibility_feedback_updated` with `old` and `new` (`enabled` and `url` each); saving the current values again is a successful no-op without an audit entry. No account is notified. `session.php` publishes the resolved link as `accessibility_feedback` (see [Session bootstrap](session.md#accessibility-feedback)).

Operators who route reports to themselves are asked to pass problems with ChitChat itself on to the project's issue form.

## Registration protection

```text
GET  /api/v1/admin/settings/registration-protection/get.php
POST /api/v1/admin/settings/registration-protection/update.php
```

Both require a Super-Administrator; the update also requires active privileged step-up. Each setting is an optional override of a server default from the environment:

| Setting | Server default | Range |
|---|---|---|
| `rate_limit_max_attempts` | `RATE_LIMIT_REGISTRATION_MAX_ATTEMPTS` | 1–100 |
| `rate_limit_window_seconds` | `RATE_LIMIT_REGISTRATION_WINDOW_SECONDS` | 60–86400 |
| `min_fill_seconds` | `REGISTRATION_MIN_FILL_SECONDS` | 0–60 (0 disables) |
| `proof_of_work_bits` | `REGISTRATION_PROOF_OF_WORK_BITS` | 0–22 (0 disables) |

The update body sets all four; `null` (or an omitted field) removes the override so the server default applies:

```json
{
  "rate_limit_max_attempts": 10,
  "rate_limit_window_seconds": null,
  "min_fill_seconds": 5,
  "proof_of_work_bits": null
}
```

Both endpoints return `{"registration_protection": {"overrides": {…}, "defaults": {…}, "effective": {…}}}`. Changes are audited as `system.registration_protection_updated` with the old and new overrides. Unlike `system.settings_updated`, they do not notify every account, because they tune abuse resistance rather than an installation policy that affects people's data. See `docs/api/authentication.md` for how registration applies them.

## Public policy disclosure

```text
GET /api/v1/session.php
```

The session response includes:

- `registration_enabled`, used by the browser to hide closed registration;
- the effective direct-message retention description and number of days;
- the direct-message administrative-inspection policy;
- current privileged step-up status and configured maximum age under `security.privileged_step_up`.

The server still enforces registration, retention, role authorization, and step-up freshness regardless of what a client displays.


## Installation icon

See [installation-icon.md](installation-icon.md) for the Super-Administrator setting, server preview, public discovery and cache contract.

See [installation-theme.md](installation-theme.md) for the Super-Administrator installation theme: upload, removal, download, the served files and their cache contract.
