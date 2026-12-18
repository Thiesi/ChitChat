# Session bootstrap and public installation metadata

`GET /api/v1/session.php` returns the ordinary PHP session/CSRF bootstrap. The
[authentication API](authentication.md#csrf-bootstrap) describes cookies, CSRF,
user and privileged step-up state. The additions below are available before
sign-in and remain present for members and guests; every existing v1 field stays.

## Application and capabilities

```json
{
  "application": {"name": "The Common Room", "version": "3.3.0"},
  "capabilities": {
    "schema_version": 1,
    "signed_in_sessions": true,
    "moderated_username_change": true,
    "native_passkey_origins": false,
    "native_auth_handoff": false
  }
}
```

- `application.name` is the same effective public name the browser displays,
  including a database override and falling back to `APP_NAME`. No admin role or
  HTML scraping is required. The browser health endpoint keeps its existing
  environment-default branding contract.
- `application.version` is `Config.applicationVersion`: by default the deployed
  release version, with `APP_VERSION` available as an explicit custom-build
  override. Leave it unset for ordinary installations and remove stale pins
  when upgrading. There is no
  independent API version constant. Published release values use SemVer, which
  clients compare semantically rather than lexicographically. A custom operator
  value that cannot be parsed means unknown for version comparisons; capability
  presence is the safer feature check. The `3.3.0` above is an example, not a
  forced override of the configured version during development.
- `capabilities.schema_version` identifies this additive discovery schema.
  Clients ignore unknown capability keys and continue to accept additive fields.
- **moderated_username_change** is true on servers where a moderator can
  require a new username: `user.username_change`, `403 username_change_required`
  and `POST /api/v1/account/username.php`. See [Required username changes](username-change.md).
- **lookups_by_post** is true on servers whose people, mention and administration
  lookups also accept `POST` with their parameters in a JSON body, so typed text
  stays out of request addresses. Missing or false means only the `GET` form
  exists. See [Lookups that carry typed text](lookups.md).
- **native_passkey_origins** is true only when WebAuthn is enabled and
  **NATIVE_ANDROID_APPS** contains at least one trusted package/certificate pair.
  It describes configured server support, not proof of Digital Asset Links
  deployment or trust in any particular APK. See the [MFA API](mfa.md#native-android-passkey-clients).
- **native_auth_handoff** is true only with trusted Android apps, an enabled
  sign-in provider, explicit HTTPS **APP_ORIGIN**, the same
  **OIDC_REDIRECT_ORIGIN**, and the integrated browser confirmation page.
  It describes server support, not APK attestation, app delivery or a completed
  sign-in. See [Native browser authentication](native-auth.md).

On older servers, missing `application` or `capabilities` means unknown, never
confirmed support. Clients fall back to host/default branding and disable new
unadvertised native-authentication flows; CCM can explain that the server needs
an update. False means this installation does not currently offer the feature.
Feature discovery guides presentation and never replaces server authorization.
No private settings, credentials, credential IDs, user handles, device identifiers
or other-user state are included. Existing `web_push.enabled` and
`web_push.vapid_public_key` remain the shared Web Push discovery contract.

The independent top-level `attachments` policy is documented in
[upload policy discovery](attachments.md#upload-policy-discovery), when present.

`uploads_allowed` (#496) says whether the signed-in account may upload attachments or a
profile picture right now: `true`, `false` (guests, or while the installation's uploads
need trust the account doesn't have) or `null` while signed out. Show upload controls only
when it is exactly `true`; `uploads_allowed_changed` events say when to read it again. See
[upload trust](upload-trust.md).

## Sign-in decoration

`sign_in_decoration` is `null` (none), `"winter"`, `"spring"` or `"celebration"`: the seasonal decoration a Super-Administrator chose for the signed-out sign-in screen ([system settings](system-settings.md#sign-in-decoration)). It is present in every payload, signed out and signed in. Clients render nothing for `null` and for values they do not recognise, so later options are additive; on older servers a missing field means no decoration.

## Sign-in description

`sign_in_description` is a string or `null`, and `sign_in_description_lang` is `"de"`, `"en"` or `null` (#429). They are the installation's own short description for signed-out visitors, set by a Super-Administrator ([system settings](system-settings.md#sign-in-description)). Both are present in every payload, signed out and signed in. `sign_in_description_lang` is `null` exactly when `sign_in_description` is `null`. On older servers, missing fields mean no description.

The string is plain text of at most 1000 characters, exactly as stored: what the administrator typed, with line endings normalised to `\n` and trimmed. Render it the way the web sign-in page does:
- split it into paragraphs at blank lines, that is, one or more lines that are empty or contain only spaces or tabs;
- inside a paragraph, each remaining `\n` is a line break;
- never interpret it as Markdown or HTML, and don't make URLs clickable;
- mark it with `sign_in_description_lang`, for screen readers.

The web page heads it "About {application name}" in the interface language.

## Accessibility feedback

`accessibility_feedback` is `{"url": "…"}` or `null`: where "Report an accessibility problem" leads ([system settings](system-settings.md#accessibility-feedback)). The `url` is already resolved: the ChitChat project's issue form unless a Super-Administrator saved their own `https:` page or `mailto:` address. It is `null` only when the link has been switched off. It is present in every payload, signed out, signed in and for guests, because the problem may be with signing in. Clients open it outside the app (a new browser tab with `noopener noreferrer`, or the system's mail app for `mailto:`) and show nothing for `null`. On older servers a missing field means no link.

## ChitChat for Android

`android_app` is `null` or an object. The bundled web client uses it to point members to ChitChat for Android ([system settings](system-settings.md#read-settings), #417):

```json
{
  "store_url": "https://play.google.com/store/apps/details?id=de.networkxxiii.chitchat&referrer=chitchat_server%3Dchat.example.org",
  "open_url": "intent://connect?server=chat.example.org#Intent;scheme=chitchat;package=de.networkxxiii.chitchat;S.browser_fallback_url=https%3A%2F%2Fplay.google.com%2Fstore%2Fapps%2Fdetails%3Fid%3Dde.networkxxiii.chitchat%26referrer%3Dchitchat_server%253Dchat.example.org;end",
  "server_address": "chat.example.org"
}
```

- **When it's an object:** only when a Super-Administrator switched the setting on and this release knows the app's Play listing. Until a release adds that listing, it is always `null`.
- **`server_address`:** the address members type into the app. It's the host of `APP_ORIGIN`, lowercase, with `:port` only when a port is given and isn't 443, and never a path. It is never taken from the request's `Host` header. It is `null` when `APP_ORIGIN` isn't set or isn't `https` (local development).
- **`store_url`:** the Play listing. With an address, it carries the referrer `chitchat_server=<server_address>`, so a newly installed app can prefill this server. Without one, it's the plain listing.
- **`open_url`:** an Android intent link that opens an installed app with this server prefilled, falling back to `store_url`. It is `null` without an address.
- **Encoding:** both links are built with RFC 3986 encoding. The referrer key `chitchat_server`, the scheme `chitchat` and its host `connect` are a fixed contract with the app.
- **Prefill only:** the app fills in "Where do you chat?" and the person confirms. It never connects or signs in by itself.
- **Presence:** the key appears in every payload, signed out, signed in and for guests.
- **It's optional:** native apps don't read it, and no client may depend on it. A missing field means show nothing.

## Revision-review privacy disclosure

`privacy.message_revisions` retains its existing fields but corrects
`participant_notification` to **true**, matching the successful-review audit
trigger. An authorized successful review creates a durable `revision_review`
notification for the room message's author, or for both direct-message
participants. Accounts already closed are excluded. This does not notify every
member of a room. Failed or unauthorized reviews do not create successful-access
notifications. Push delivery and notification read state remain separate.

`admin_review_enabled` and `admin_review_role` still reflect installation
configuration. `reason_required` and `audit_each_review` stay true. This correction
neither enables review nor expands who may inspect revisions, and it does not
change the non-E2EE and retention disclosures for direct messages.

## Stewarding pages

`stewarding` (#456, additive) says which Stewarding pages the signed-in member may
use. It is `null` for guests and signed-out visitors.

```json
{
  "stewarding": {
    "administration": true,
    "moderation": true,
    "direct_message_inspection": false,
    "revision_review": false,
    "system_status": true,
    "operational_settings": false
  }
}
```

Each value answers who the page's API lets in, so a client can show a link only
where it leads somewhere. The role-only values use the same rule as their API; the
room-based parts of **administration** and **moderation** mirror the API's own
checks, and tests pin them:

- **administration** (`admin.php`): Super-Administrator, Administrator or Chat
  Administrator, or the owner of a room, including a deleted one (they can restore
  it there).
- **moderation** (the moderation queue): any of those roles or Global Moderator,
  or the owner or a moderator of a room, including a deleted one.
- **direct_message_inspection** and **revision_review**: the installation's
  policy is enabled (`privacy.direct_messages.admin_inspection_enabled`,
  `privacy.message_revisions.admin_review_enabled`) and the member has its role:
  `super_admin` means only a Super-Administrator, `admin` any Administrator.
- **system_status**: Super-Administrator or Administrator.
- **operational_settings**: Super-Administrator.

The answer is computed per request; a role or room change shows on the next
`session.php`. The APIs still check every request, so this is a hint for
navigation, not a grant.

## Installation policies

Public `policies` and authenticated `user.rules` are documented in
[installation policies and rules acceptance](policies.md). Missing fields mean
unknown on older servers; None defaults preserve existing behavior.

See [password recovery](password-recovery.md) for the private `user.recovery_key` status, once-only key disclosure, dedicated reset MFA flow, and password-change/admin-reset rotation policy.

The signed_in_sessions capability advertises the [registered-login list and revocation API](signed-in-sessions.md). Missing or false means unsupported. It does not assert that a device is online.

The additive capabilities.totp flag is true only with integrated enrollment UI and a usable key source. Missing means unknown; false means enrollment is unavailable. It does not mean an account's enabled MFA is bypassed. See [TOTP](totp.md).

Session bootstrap adds mfa_pending: {methods:[...]} | null for the session's valid pending MFA login/restoration, including provider redirects to /?mfa=continue. It returns only the existing method names, no account identity or primary-proof data. Absent, expired, version-invalid or wrong-transport contexts return null; native continuation retains its session/transaction binding and may change networks. Reconciliation happens before returning csrf_token, since clearing expired context rotates that token. Use this field on provider return instead of guessing from installation capabilities.
