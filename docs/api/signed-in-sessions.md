# Signed-in sessions

Client check: GET /api/v1/session.php advertises **capabilities.signed_in_sessions: true**.
Missing or false means unsupported. The API is additive to v1, using the existing
PHP cookie. Public session IDs identify logins; they are not credentials.

## List

GET /api/v1/account/sessions/list.php requires a member or guest login.
All responses use Cache-Control: no-store.

~~~json
{"sessions":[{"id":"<opaque 43-character id>","current":true,"created_at":"2026-11-09T12:00:00+00:00","last_active_at":"2026-11-09T12:05:00+00:00","client_hint":"Firefox on Windows","device_label":null}],"maximum_sessions":50}
~~~

`client_hint` is a short, server-derived classification of the User-Agent seen at sign-in (only the classification is stored). Native clients should send a User-Agent containing `ChitChat-Mobile` (for example `ChitChat-Mobile/1.4.0 (Android 15)`) on every request, so their logins show as "ChitChat app on Android". Anything unrecognised shows as "Unknown client".

Current comes first; others sort by last activity then ID descending. Only active
logins for this account/version appear. These are server-issued logins, **not
online devices or proof a client still holds a cookie**. Authenticated background
HTTP counts as activity. Last activity is written at most every five minutes and
displayed to minute precision; push workers do not touch it.

A sign-in unused for `SESSION_IDLE_DAYS` days (default 30, accepted 1-365) ends.
Any signed-in request counts as use. Activity is recorded at most every five
minutes, and five minutes' grace covers that. Page loads, health checks and static
files don't count; the pages' own API calls do. Receiving push notifications
doesn't count either, so a device that only receives them is signed out after the
period. The registry enforces the period itself, whether or not PHP's session
garbage collection has deleted the session yet ([INSTALL.md, PHP
sessions](../../INSTALL.md#php-sessions)). The holder's next request gets **401
authentication_required** (session.php answers `user: null`), never
session_revoked, and its event stream ends with forced_logout reason
session_invalidated. An ended login leaves this list at once and stops receiving
push. Maintenance then retires it and deletes its push subscriptions
([maintenance](../operations/maintenance.md#idle-sign-ins)). A changed
`SESSION_IDLE_DAYS` takes effect for a login at its next use or at the next
maintenance run, whichever comes first. Guests keep their own shorter idle and
maximum lifetimes ([guest access](guest-access.md)).

The hint classifies a bounded User-Agent into a conservative client/OS label.
The registry stores no raw User-Agent, IP or location. A validated device label
from an existing bound push registration may appear. Labels are untrusted display
text. No PHP SID, binding token/hash, endpoint or encryption key appears here.

## Revoke one

POST /api/v1/account/sessions/revoke.php with {"id":"<id>"} requires CSRF.

- 200 {"revoked":true}; an own already-revoked record is idempotent while retained.
- 404 session_not_found for unknown/unowned records, including after pruning.
- 409 current_session: use logout to end this login.
- 400 validation_error for a malformed ID.

## Revoke other logins

POST /api/v1/account/sessions/revoke-others.php with {} requires CSRF and current
privileged step-up for members, including provider-only accounts. Guests can
revoke their own other records without step-up. Returns 200 {"revoked_count":N}.

Repeating a lost-response request is safe: the current public ID, private binding,
PHP SID and account version stay unchanged. Logins successfully created after
this transaction are allowed. Both mutations share a default 60 attempts/hour/
account limit, with standard 429 rate_limited, Retry-After and
error.retry_after_seconds. Failed mutations still count. Listing has no mutation quota.

## Enforcement and lifecycle

A revoked holder's next authenticated HTTP request receives **401 session_revoked**
("You were signed out from another device. Sign in again."), then local PHP
authentication is cleared. Only a matching ID **and private holder proof** gets
this reason. Missing/unregistered rows fail closed; reads never recreate them.
Account/version invalidation retains its previous behavior. Fetch a fresh
anonymous bootstrap before signing in again.

Revocation atomically removes the login's push subscriptions and records a
secret-free audit. Subsequent dispatch attempts recheck the registered login; an
in-flight provider request cannot be recalled. SSE checks before each event
batch, closes only the revoked connection with forced_logout reason
session_revoked, and publishes no user-wide logout.

Successful full password/MFA/provider/sign-up/restoration/recovery/guest
authentication issues a record. Pending proof is not a login. Same-account SID
rotation and native step-up/picture/link retain it; a genuine new login retires
the replaced browser login. Authenticated native handoffs record/recheck the
originating login under the account lock before effects.

At most 50 unretired logins/account are retained, idle-expired ones included.
A new proven login retires the least recently used when necessary. Password/version changes, account closure,
guest ending and MFA disable invalidate the corresponding logins and push.
Maintenance prunes retired metadata after seven days. Export includes safe
public metadata only, excluding private bindings.

Migration 0051 deliberately signs out previous unregistered sessions once.
See the [operator notes and announcement](../operations/session-registry-upgrade.md).

An SSE stream re-checks its registered login after fetching a visible batch and before writing that batch. If the holder was revoked, the fetched events are discarded and only the top-level forced_logout event with reason session_revoked is emitted for that connection. Other invalid/retired holder proofs use session_invalidated. Other registered logins keep their own streams. This check does not create an account-wide forced_logout event in the event ledger.
