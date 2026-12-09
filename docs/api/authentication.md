# Authentication API

All responses are JSON. Error responses use this shape:

```json
{
  "error": {
    "code": "machine_readable_code",
    "message": "Human-readable explanation."
  }
}
```

HTTP 429 errors with `rate_limited` or `login_throttled` additionally include a
positive integer `error.retry_after_seconds` and the same value in the standard
`Retry-After` response header (seconds, rounded up). For example:

```json
{"error":{"code":"rate_limited","message":"Too many requests. Try again in approximately 60 seconds.","retry_after_seconds":60}}
```

The delay estimates when the blocking window expires. For login it covers both
the canonical-username and source-IP rolling limits. Concurrent attempts can
change it; it does not guarantee the next request will succeed or authorize
automatic replay of an operation. Older servers may omit both values; clients
must treat an absent delay as unknown rather than parse the English message.
Other errors, including the guest concurrency cap, do not invent a retry delay.

PHP session cookies are HTTP-only. In production they must also be secure.

## CSRF bootstrap

### `GET /api/v1/session.php`

Returns the current authenticated user or `null`, plus a CSRF token and current privileged step-up state:

```json
{
  "csrf_token": "64-character hexadecimal token",
  "user": {
    "id": 1,
    "username": "Alice",
    "roles": ["super_admin"]
  },
  "security": {
    "privileged_step_up": {
      "active": false,
      "method": null,
      "verified_at": null,
      "expires_at": null,
      "max_age_seconds": 600
    }
  }
}
```

For an anonymous session, `user` is `null` and step-up is inactive.

Public `application`, `capabilities`, and revision-notification policy metadata
are documented in [session bootstrap](session.md). These additions are available
before sign-in and do not change the cookie/CSRF contract.

The top-level `attachments` block describes effective upload limits, MIME lists
and separate room/direct upload quotas for signed-in members; it is `null` for
anonymous and guest sessions. Missing means unknown on older servers. See
[upload policy discovery](attachments.md#upload-policy-discovery).

Send the token in the `X-CSRF-Token` header for every POST endpoint below.

## User authentication

### `POST /api/v1/register.php`

```json
{
  "username": "Alice",
  "password": "correct horse battery staple",
  "birth_date": "1990-05-12"
}
```

`birth_date` is optional. When supplied, it uses `YYYY-MM-DD`, cannot be in the future, and is used to enforce room minimum ages.

Registration also carries bot-resistance fields:

```json
{
  "website": "",
  "challenge_nonce": "6f1c…",
  "challenge_solution": "48213"
}
```

- `website` is a decoy field the browser keeps hidden from people. Any non-empty value is rejected with `400 registration_rejected`.
- `challenge_nonce` and `challenge_solution` answer a challenge from `GET /api/v1/registration-challenge.php`, which returns `{"challenge": {"nonce": "…", "bits": 16}}`, or `{"challenge": null}` when both checks are disabled. The challenge is stored in the session and consumed by every submission, successful or not.
- The solution is a decimal counter such that `SHA-256(nonce + ":" + solution)` starts with at least `bits` zero bits. A wrong or malformed solution is rejected with `400 registration_challenge_failed`.
- A submission sooner than the minimum fill time after the challenge was issued is rejected with `400 registration_too_fast`; one without a matching challenge with `400 registration_challenge_missing`; and one more than 30 minutes after it with `400 registration_challenge_expired`.

The minimum fill time and puzzle difficulty default to `REGISTRATION_MIN_FILL_SECONDS` and `REGISTRATION_PROOF_OF_WORK_BITS` and can be overridden by a Super-Administrator; see `docs/api/system-settings.md`. Registration attempts count against the per-IP `registration` rate limit before these checks run.

Usernames are 3-32 ASCII characters. They begin with a letter or number and may additionally contain `.`, `_`, and `-`. Uniqueness is case-insensitive.

Passwords must contain at least 12 characters, must not contain the username, and may contain up to 4096 characters.

The first account is atomically assigned the `super_admin` role. A successful registration also authenticates the new account and rotates the session identifier and CSRF token.

### `POST /api/v1/login.php`

```json
{
  "username": "Alice",
  "password": "correct horse battery staple"
}
```

Failed attempts are recorded by canonical username and remote IP. After the configured threshold, login returns HTTP 429 until the rolling lock window expires.

Active bans are checked before a session is created. Login rotates the session identifier and clears any previous privileged step-up state.

### `POST /api/v1/logout.php`

No body is required. The server clears authentication, privileged step-up state, and CSRF state, expires the cookie, and destroys the session.

For a guest, logging out also ends the guest for good (see [Guest access](guest-access.md)).

### `POST /api/v1/password.php`

Requires authentication.

```json
{
  "current_password": "correct horse battery staple",
  "new_password": "a different secure password"
}
```

Changing a password increments the account's session version, invalidating every existing session. The current request receives a newly rotated session using the new version. Any existing privileged step-up is cleared.

An account created through Google or Twitch has no password. It sets its first one with the same request: `current_password` is ignored (send `""`), and active privileged step-up is required instead. The audit action is then `auth.password_set`.

## Sign in with NETWORK XXIII, Google or Twitch

Configured providers are listed in `session.php` as `sign_in_providers` (`[{"id":"google","label":"Google"}]`), always in the order `networkxxiii` (label "NETWORK XXIII", #441), `google`, `twitch`. Every round trip uses the OpenID Connect authorization-code flow with PKCE, a state bound to the browser session (single use, 10 minutes) and a nonce; only the `openid` scope is requested, and only the provider plus its `sub` identifier is stored. The provider redirects back to `GET /api/v1/oidc/callback.php`, which answers with a redirect; failures append `sign_in_error=<message>` to the page the attempt started from.

The NETWORK XXIII central login grants access per service. For it, every round trip also requires the ID token's `nx_services` claim to be an array of strings that contains `chitchat`; otherwise it fails with `sign_in_error=Your NETWORK XXIII account doesn't have access to ChitChat.` before anything else happens (nobody is signed in, connected or offered a sign-up), and is audited as `auth.oidc_service_denied` with `provider` and `purpose` only. Google and Twitch have no such claim.

When an opt-in `SESSION_COOKIE_SAMESITE=Strict` cookie is withheld on a provider's
cross-site return, the web callback first answers with a non-cacheable HTML
recovery page (200), with no `Set-Cookie` and without starting a PHP session.
Its same-site document navigation carries the original cookie. Verification
then uses only that session's unexpired, unused state; an existing signed-in
account is preserved during recovery. A received cookie (including the default
Lax mode) goes directly to verification. Missing or malformed state fails
closed, and recovery without a cookie stops after one bounce. This does not
relax the state, nonce, PKCE or purpose checks, or change API response fields.
The separate [native handoff](native-auth.md) uses its own bound interstitial.

### `GET /api/v1/oidc/start.php?provider=google`

Sign-in. Redirects to the provider. Afterwards:

- a connected account is signed in (bans, maintenance lockdown and MFA apply as with a password; with MFA the browser lands on `/?mfa=continue` and finishes with the passkey or recovery-code endpoints);
- an unknown provider account may create a ChitChat account, if registration is open and no lockdown is active: the browser lands on `/?sign_up=continue` and `session.php` reports `pending_sign_up` (`{"id":"google","label":"Google"}`) for 10 minutes.

Rate-limited per IP address (`oidc_sign_in`) and audited as `auth.oidc_sign_in`.

### `POST /api/v1/oidc/register.php`

Requires CSRF and a pending provider sign-up. Creates the account without a password and signs it in. The registration rules and bot protection of `register.php` apply unchanged (rate limit, honeypot, proof-of-work challenge, registration switch, lockdown).

```json
{
  "username": "new_member",
  "birth_date": null,
  "website": "",
  "challenge_nonce": "…",
  "challenge_solution": "…"
}
```

Returns `201` like `register.php`. `409 identity_taken` if the provider account was connected elsewhere meanwhile; `400 oidc_sign_up_expired` without a pending sign-up.

### `POST /api/v1/oidc/cancel-sign-up.php`

Requires CSRF. Forgets a pending provider sign-up.

### `POST /api/v1/oidc/link.php`

Requires authentication, CSRF and active privileged step-up. Body `{"provider":"google"}`; returns `{"url": "…"}` to send the browser to. Afterwards the provider is connected (`/account.php?connected=google`). A provider account can be connected to one ChitChat account only. Audited as `account.identity_linked`.

### `POST /api/v1/oidc/begin.php`

Requires CSRF. Body `{"provider":"google","purpose":"step_up"}` or `{"provider":"google","purpose":"restore"}`; returns `{"url": "…"}`. These purposes change something, so unlike sign-in they never start from a plain link.

- `step_up` (requires authentication): confirms a sensitive action, as `step-up.php` does with a password. The browser opens the URL in a separate window; it ends on `/step-up-complete.php`, which reports back to the ChitChat tab and closes. What the provider is asked for, and what a completed step-up proves:
  - NETWORK XXIII: `prompt=login` and `max_age=0`. The token must carry an `auth_time` from this attempt, so the step-up proves a fresh sign-in there.
  - Google: `max_age=0`. Google's discovery document lists no `auth_time` claim, so a Google step-up proves that this browser currently has a Google session for the connected account, not that Google asked for the password again.
  - Twitch: `force_verify=true`, which asks Twitch to show its confirmation screen. Twitch's discovery document lists no `auth_time` claim either.
  - A reported `auth_time`, from any provider, must be an integer from the start of the attempt (minus 60 s) to now (plus 60 s), or the step-up is refused (#445). The native flow applies the same rule.
  - For a confirmation that needs a fresh sign-in, add a passkey: it then becomes the required method.

   The provider account must be the one connected to the signed-in account. Accounts with MFA keep using a passkey or recovery code. Shares the `privileged_step_up` rate limit and its audit actions, with `method` set to the provider.
- `restore`: restores a closing account connected to that provider account, exactly like `account/restore.php` but without the password, including the MFA continuation (`/restore-account.php?mfa=continue`).



Sensitive administrative actions require recent reauthentication with the current account password in addition to ordinary session authentication, CSRF, role authorization, and any action-specific reason or audit requirements.

### `POST /api/v1/step-up.php`

Requires authentication and CSRF.

```json
{
  "password": "current account password"
}
```

Successful response:

```json
{
  "privileged_step_up": {
    "active": true,
    "method": "password",
    "verified_at": "2026-07-17T11:20:00+00:00",
    "expires_at": "2026-07-17T11:30:00+00:00",
    "max_age_seconds": 600
  }
}
```

The default lifetime is ten minutes and is configured with `PRIVILEGED_STEP_UP_MAX_AGE_SECONDS`, which accepts 60-3600 seconds.

Step-up state is stored only in the current PHP session and is bound to the current user ID and session version. It is cleared or becomes invalid after:

- expiry;
- login or registration session rotation;
- logout;
- password change;
- administrator password reset of the current account;
- kick, ban, or any other session-version change;
- any authentication failure that causes the session to be cleared.

Ten verification attempts are allowed per account and source IP in a fifteen-minute database-backed window. The eleventh attempt returns HTTP 429. Incorrect passwords return HTTP 403 with `step_up_invalid_credentials`; missing or expired elevation at a protected endpoint returns HTTP 403 with `step_up_required`.

Successful and failed password verifications create `auth.privileged_step_up_succeeded` or `auth.privileged_step_up_failed` audit entries. Passwords are never written to audit metadata.

The bundled browser client displays an accessible current-password dialog after `step_up_required`, establishes elevation, and retries the original JSON POST exactly once. An active elevation is reused for later protected actions in the same browser session until it expires.

This mechanism is password reauthentication, **not multi-factor authentication**. It reduces exposure from an unattended or opportunistically reused authenticated browser session, but it does not protect against compromise of both the session and account password.

Protected actions currently include:

- administrative direct-message inspection;
- administrative message-revision review;
- global role replacement;
- administrator password reset;
- registration and retention-policy updates.

Ordinary room moderation, kicks, bans, unbans, invitation management, and read-only system status do not require step-up. They are reversible and audited, and moderators use them directly from the chat.

## Administrative account controls

These endpoints require the `super_admin` or `admin` role. Administrators cannot act on their own account. Only a Super-Administrator may act on another Super-Administrator.

### `POST /api/v1/admin/kick.php`

```json
{
  "target_user_id": 42,
  "reason": "Optional reason"
}
```

Increments the target's session version without creating a persistent ban.

### `POST /api/v1/admin/ban.php`

```json
{
  "target_user_id": 42,
  "reason": "Policy violation",
  "expires_at": "2026-08-01T12:00:00+02:00"
}
```

`expires_at` may be `null` for an indefinite ban. Creating a ban invalidates all existing sessions.

### `POST /api/v1/admin/unban.php`

```json
{
  "target_user_id": 42
}
```

Revokes all currently active bans for the target account.

### `POST /api/v1/admin/reset-password.php`

Requires active privileged step-up.

```json
{
  "target_user_id": 42,
  "new_password": "replacement secure password"
}
```

Applies the normal password policy and invalidates all existing sessions for the target.

## Session invalidation

Each authenticated session stores the user's current `session_version`. Every authenticated request reloads the user, verifies that version, and checks for an active ban. Kicks, password changes, administrator resets, and bans increment the stored database version, so stale sessions stop authenticating on their next request. Privileged step-up is bound to the same version and therefore cannot outlive that invalidation.

## Auditing

Registration, first-user promotion, password changes, administrator resets, kicks, bans, unbans, and both successful and failed privileged step-up attempts create records in `audit_log`. The log stores the actor, action, subject, metadata, remote IP, and timestamp, but never receives password values.

## Community rules at account creation

Password registration and provider completion at `oidc/register.php` send
`accepted_rules_version` when discovery publishes community rules. The abuse
challenge is checked before rules acceptance and account mutation. Login remains
available while rules acceptance is pending. See [policy contract](policies.md).

See [password recovery](password-recovery.md) for the private `user.recovery_key` status, once-only key disclosure, dedicated reset MFA flow, and password-change/admin-reset rotation policy.

Registered logins are enforced on every authenticated request. A revoked holder receives 401 session_revoked once before its local PHP authentication is cleared. A login that went unused for `SESSION_IDLE_DAYS` days gets 401 authentication_required instead, because nobody signed it out. A fresh bootstrap establishes the anonymous CSRF context for signing in again. Version-invalidated logins retain the previous behavior. See [signed-in sessions](signed-in-sessions.md) and the [one-time upgrade sign-in](../operations/session-registry-upgrade.md).
