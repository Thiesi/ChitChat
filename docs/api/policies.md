# Installation policies and community-rules acceptance

Policy discovery is public. An installation has four documents: community
rules, terms of service (`terms`), privacy policy and legal notice. Acceptance
is recorded only for community rules; the others are informational. Each
document can be **None**, **hosted** (Markdown written in Operational settings)
or **external** (an HTTPS link). The defaults are **None** for all four: no
links are published and no new write gate applies. These are additive API v1
fields; missing fields on older servers mean unknown. Before #429, only rules
and privacy could be hosted, the legal notice was a link only, and there was
no `terms`.

## Discovery and account status

`GET /api/v1/session.php` adds:

```json
{
  "policies": {
    "rules": {"url": "https://chat.example/rules.php", "version": 1, "updated_at": "2026-11-08T12:00:00+00:00"},
    "privacy": {"url": "https://chat.example/privacy.php", "updated_at": "2026-11-08T12:00:00+00:00"},
    "legal_notice": {"url": "https://chat.example/legal-notice.php"},
    "terms": {"url": "https://chat.example/terms.php", "updated_at": "2026-11-30T12:00:00+00:00"}
  },
  "user": {
    "rules": {"accepted_version": 0, "accepted_at": null, "acceptance_required": true}
  }
}
```

Each discovery document is `null` when None, and otherwise an object with `url`
and, depending on the document, `version` (rules only) and `updated_at` (rules,
privacy, terms). `legal_notice` is always `{url}` alone, whether hosted or
external. `terms` is new in #429 and `null` unless configured. URLs are
absolute: an admin-saved HTTPS external URL, or the hosted page URL
(`/rules.php`, `/privacy.php`, `/legal-notice.php`, `/terms.php`). Hosted pages and privacy-notification
links use the first configured origin in this order: `APP_ORIGIN`,
`OIDC_REDIRECT_ORIGIN`, `WEBAUTHN_ORIGIN`, then the validated request Host and direct
HTTPS state. Set `APP_ORIGIN` to the canonical public scheme, host and optional
port (no path), especially behind TLS termination: CCM opens these absolute URLs
directly, and PHP might otherwise see HTTP. Its scheme/host are normalized and
default ports removed; HTTPS is required outside loopback development/tests.
Forwarded host/protocol headers are not trusted. CLI reads without a configured
origin or HTTP host use localhost; these are not public deployment URLs.

`user` remains `null` while signed out. Signed-in members **and guests** receive
`user.rules`, including in login, registration and guest-start response users.
No acceptance record means version 0 and `accepted_at: null`. Existing user and
session fields remain present. Discovery guides the UI; the server checks the
current database policy again for every gated mutation.

## Read and accept

`GET /api/v1/policies/show.php?document=rules|privacy|legal_notice|terms` is public and returns:

```json
{"document":{"source":"hosted","url":"https://chat.example/rules.php","html":"<h2>Community rules</h2>\n","markdown":"# Community rules","lang":"en","translation":null,"version":1,"updated_at":"2026-11-08T12:00:00+00:00","change_summary":"Be kind."}}
```

External documents have `source: "external"`, their configured URL, and **null**
`html` and `markdown`. The server never fetches external documents. None returns
`404 policy_document_not_found` for every document, including `legal_notice`
and `terms`; an unknown document name returns `400 validation_error`. Clients
follow discovery URLs rather than constructing hosted paths.

**Languages (#429).** `lang` is the language of the main text, `"de"` or
`"en"` (`"en"` for every document saved before #429). For a hosted document,
`translation` is `null` or an optional translation in the other language:

```json
{"document":{"source":"hosted","url":"https://chat.example/terms.php","html":"<h2>Nutzungsbedingungen</h2>\n","markdown":"# Nutzungsbedingungen","lang":"de","translation":{"lang":"en","html":"<h3>Terms of service</h3>\n","markdown":"# Terms of service"},"version":0,"updated_at":"2026-11-30T12:00:00+00:00","change_summary":null}}
```

`markdown` and `html` always hold the main text, and the translation is never
merged into them, so a client that ignores `translation` still shows the
binding text. `translation.html` renders headings one level lower than the main
text (Markdown `#` and `##` become `h3`), for showing it under a heading of its
own; the browser page heads it "English version" or "Deutsche Fassung" and marks
each part with its `lang`. External documents have `translation: null`.

The browser UI's public `/rules.php`, `/privacy.php`, `/legal-notice.php` and
`/terms.php` pages use the same `ChitChat\Policy\PolicyService::publicDocument()`
read: hosted data, 302 to the saved external HTTPS URL, or 404 for None.

`POST /api/v1/policies/accept.php {"version":1}` requires an authenticated member
or guest and the current `X-CSRF-Token`. It returns `{"rules":{...}}` with the
new account status. `409 rules_version_outdated` means the supplied version is
no longer current, or rules are no longer published; refresh discovery before
asking again. Repeated acceptance of the same current version is idempotent and
preserves the original acceptance timestamp.

## Account creation

Password registration (`register.php`), provider signup completion
(**`oidc/register.php`**) and `guest/start.php` accept the optional JSON integer
`accepted_rules_version`. With rules configured, it must match the current
version:

- absent: `400 rules_acceptance_required`;
- stale: `409 rules_version_outdated`;
- wrong JSON type: `400 validation_error`.

The order is existing abuse throttle/challenge/honeypot, then rules acceptance,
then account/guest/provider mutation. A rejected attempt does not create an
account or link an identity, and a verified provider signup remains pending for
a retry. Creation and acceptance are committed in the same transaction, with a
rules-row lock preventing an intervening publication. Clients refresh the
existing one-use challenge before retrying a rejected signup.

Terms of service have **no acceptance record and no version**. When `terms` is
published, the web client's registration wording names the terms next to the
rules ("I agree to the community rules and terms of service of …"), but the
request still carries only `accepted_rules_version`; nothing about the terms is
sent or stored.

## Gated writes and exceptions

Until current rules are accepted, these operations return
`403 rules_acceptance_required`: room and DM sends, edits, attachment uploads,
adding reactions, private pings, and uploading a profile picture (including a
cropped provider picture). Rules-row locks serialize checks with the content
transaction and a material publication. Existing membership, authorization,
ban/mute, file-limit and rate-limit checks continue to apply.

These controls stay available: reading, discovery and search; sign-in and
sign-out; accepting rules; block/unblock and ignore/unignore; reporting;
removing one's messages, reactions or avatar; password, MFA, passkey and identity
management; device/push revocation and preferences; privacy/display preferences;
export, account closure and restoration; all moderation and administration,
including policy editing. Internal moderation notices remain available. A
pending rules acceptance does not grant any extra permission for these actions.
No new SSE event or automatic content replay is introduced.

The same write set is gated by `403 username_change_required` while a moderator
requires a new username; `rules_acceptance_required` takes precedence when both
apply ([required username changes](username-change.md)).

## Administration

All administration routes require a member with the **Super-Administrator**
role, consistent with other installation settings:

- `GET /api/v1/admin/policies.php` returns
  an object with `policies.rules`, `policies.privacy`, `policies.legal_notice`
  and `policies.terms`. Each contains `source`, `markdown`, `url`, `lang`,
  `translation` (`null` or `{lang, markdown}`), `version`, `updated_at` and
  `change_summary`. Before #429, `legal_notice` contained only `url`; that key
  is still there.
- `POST /api/v1/admin/policies/update.php` requires CSRF and privileged step-up,
  for every document.
  Body: `{"document":"rules","source":"hosted","markdown":"# Rules","url":null,"lang":"en","translation":null,"material":true,"change_summary":"What changed"}`.
  `document` is rules, privacy, legal_notice or terms; `source` is none, hosted
  or external. `lang` (`"de"` or `"en"`) and `translation` (`null` or
  `{"lang":"en","markdown":"…"}`) are optional, and **omitted means
  unchanged**: a client that doesn't send them (one written before #429) keeps
  the stored language and translation. Only an explicit `"translation": null`
  (or a blank translation) removes the translation. A translation must be in
  the other language than `lang`, so changing `lang` alone to the
  translation's language is `400 validation_error`; a translation is dropped
  unless the source is hosted. `material` and `change_summary` are
  ignored for legal_notice and terms. For older clients, a legal_notice request
  without `source` derives it from `url` as before #429 (a URL makes it external,
  null or empty removes it). Returns `{"document":{...}}` in the administration
  shape.
- `POST /api/v1/admin/policies/preview.php {"markdown":"# Rules"}` requires
  CSRF and the same role, **without step-up**. It stores nothing and returns
  `{"html":"<h2>Rules</h2>\n"}`. Its dedicated `policy_preview` rate limit
  defaults to 30 attempts per 60 seconds, configured with the usual
  `RATE_LIMIT_POLICY_PREVIEW_MAX_ATTEMPTS` / `_WINDOW_SECONDS` variables.

Markdown publication and preview share a **65,536-byte UTF-8 limit**, which
applies to the main text and to a translation separately. Change
summaries have a 200-character limit. External URLs must be absolute HTTPS,
at most 2048 bytes, without credentials or control characters/whitespace.

The maintained [CommonMark renderer](https://commonmark.thephpleague.com/2.x/configuration/)
escapes raw HTML, restricts links to HTTP/HTTPS/mailto, omits images, and bounds
nesting/delimiter parsing. Page-owned h1 is preserved by rendering Markdown h1
as h2. Headings, paragraphs, lists, emphasis, links and horizontal rules are
shared across the service read, JSON and preview; no client Markdown parser is
needed for the web UI.

## Versions, privacy notices, export and audit

Versions are server-assigned positive integers, monotonic per rules/privacy
document. First publication is version 1 and always material. A small fix keeps
the version while updating text and timestamp; a material edit increments it.
None removes discovery/gating but preserves the counter. Re-enabling is always
material and increments it. Switching hosted/external follows the material
choice. Acceptance is required exactly when the latest accepted version is less
than the currently published rules version.

The legal notice and the terms have **no versions**: their `version` stays 0,
only `updated_at` moves, and saving them never notifies anyone or asks anyone
to agree again.

For privacy, a material save means "tell members": one
`privacy_policy_updated` timeline notification per non-closed member, with the
optional summary. Guests are excluded. These notifications are **never pushed**
and do not require acceptance. A small privacy fix creates no notice. Rules
publication does not automatically create a privacy-policy notification.

Personal-data export adds `account.rules_acceptances`, containing only that
account's version/timestamp records. Final account tombstoning removes them.
Audits record publication source/version/materiality, the document's language
and whether it has a translation, and acceptance versions; they never contain
document or translation Markdown or change-summary text. Existing retention
and privacy controls are unchanged.
