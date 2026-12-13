# Rate limiting

ChitChat uses PostgreSQL-backed fixed-window rate limiting. Every PHP worker therefore applies the same policy without requiring Redis or in-process state.

## Security and privacy model

Each limited action has a fixed, named policy. The active row in `request_rate_limits` stores only:

- the policy name;
- a SHA-256 hash of the account/IP-derived identifier;
- the current window start;
- the attempt count and update time.

The separate `rate_limit_counters` table stores only aggregate policy outcomes. It contains no account ID, username, IP address, room ID, message ID, moderation-case ID, report category, attachment name, search term, or request body.

A request that exceeds a policy receives HTTP 429 with `rate_limited`, except for the established login path, which continues to return `login_throttled`.

Both errors include `Retry-After: <seconds>` and the identical positive integer
`error.retry_after_seconds` in the JSON error. The remaining delay is rounded up
using database time: the fixed-window expiry for ordinary policies, or the longer
remaining blocking username/IP window for login. Existing error codes and message
wording are retained. A delay is a hint, not a reservation or permission to replay
a write automatically; later attempts may extend a rolling login block. Older
servers omit these additions. The separate `guest_limit_reached` concurrency cap
has no time-based retry estimate and does not return these fields.

## Configuration

Every policy is configured by two environment variables:

```text
RATE_LIMIT_<POLICY>_MAX_ATTEMPTS
RATE_LIMIT_<POLICY>_WINDOW_SECONDS
```

Values are validated at application startup. Invalid integers and values outside the policy-specific safety bounds prevent startup rather than silently disabling protection.

The `registration` policy's environment values are server defaults: a Super-Administrator can override its attempts and window, together with the registration bot-resistance settings, under **Operational settings → Registration protection** (see `docs/api/system-settings.md`). The system-status page shows the effective values.

`LOGIN_MAX_ATTEMPTS` and `LOGIN_LOCK_MINUTES` remain supported for compatibility. They supply the default named `login` policy when the corresponding `RATE_LIMIT_LOGIN_*` variables are absent. The named variables take precedence.

| Policy | Default | Protected actions |
| --- | ---: | --- |
| `login` | 10 / 900 s | Login requests, counted by canonical username |
| `login_ip` | 30 / 900 s | Login requests, independently counted by source IP so username-targeted failures cannot exhaust a shared IP's budget |
| `password_reset` | 10 / 900 s | Password-recovery attempts by canonical username, independent of login |
| `password_reset_ip` | 30 / 900 s | Password-recovery attempts independently by source IP |
| `password_reset_challenge` | 60 / 60 s | One-use recovery challenge issuance by source IP |
| `recovery_key_management` | 10 / 3600 s | Authenticated recovery-key generation/replacement by account |
| `operator_report_counts` | 600 / 600 s | Operator report-count requests (`/api/v1/operator/report-counts.php`, #497) by source IP, counted before the bearer token is checked |
| `registration` | 5 / 3600 s | Account registration by source IP |
| `guest_start` | 5 / 3600 s | Starting a guest session by source IP |
| `privileged_step_up` | 10 / 900 s | Current-password step-up by account and IP |
| `native_auth_start` | 10 / 900 s | Native handoff starts, separately by source IP and private app binding |
| `native_auth_exchange` | 30 / 900 s | Native one-use exchanges, separately by source IP and private app binding |
| `native_auth_browser` | 60 / 900 s | Browser actions/callbacks by source IP and transaction; native cancellation by binding/IP |
| `native_auth_status` | 120 / 60 s | Read-only native status by source IP and private binding |
| `mfa_assertion` | 20 / 900 s | Passkey assertion attempts |
| `mfa_recovery` | 10 / 3600 s | One-time recovery-code attempts |
| `mfa_management` | 20 / 3600 s | Passkey and recovery-code management |
| `personal_data_export` | 5 / 3600 s | Personal-data export |
| `account_restore` | 5 / 3600 s | Explicit cooling-off restoration by canonical username and source IP |
| `account_restore_ip` | 30 / 3600 s | Explicit cooling-off restoration, independently counted by source IP so probing many usernames from one IP is bounded |
| `room_send` | 30 / 60 s | Ordinary room messages |
| `guest_room_send` | 6 / 60 s | A guest's room messages, on top of `room_send` |
| `room_ping` | 30 / 60 s | `/ping` commands, counted independently from ordinary messages |
| `typing` | 40 / 60 s | "is typing" signals in rooms and direct conversations; the browser sends at most one every 4 s |
| `room_message_mutation` | 30 / 60 s | Author room-message edits and deletions |
| `direct_message_send` | 30 / 60 s | Direct-message sends |
| `direct_message_mutation` | 30 / 60 s | Direct-message edits and delete-for-everyone |
| `attachment_upload` | 10 / 3600 s | Room attachment uploads |
| `direct_message_attachment_upload` | 10 / 3600 s | Direct-message attachment uploads |
| `room_invite` | 60 / 3600 s | Room invitations |
| `direct_message_user_search` | 120 / 60 s | Participant-facing username search |
| `message_search` | 60 / 60 s | Participant full-text search over authorized current room and direct-message bodies |
| `admin_user_search` | 120 / 60 s | Administrator user listing/search |
| `room_invitable_user_search` | 120 / 60 s | Room-scoped invitation candidate search |
| `admin_direct_message_user_search` | 120 / 60 s | Administrative DM participant search |
| `admin_direct_message_inspection` | 60 / 3600 s | Audited DM inspection pages |
| `message_revision_review` | 60 / 3600 s | Audited exact-message revision review |
| `message_report` | 10 / 3600 s | Participant submission of a room or direct-message report |
| `user_report` | 10 / 3600 s | Person-report attempts, per member or guest identity, independently of message reports |
| `username_change` | 10 / 3600 s | Choosing a new username after a moderator required one, per account |

While a moderator requires a new username, password sign-in accepts both the account's previous name and its placeholder, and `login` keys on the name as typed, so such an account has two per-username budgets until it chooses a new name. `login_ip` still applies to both.
| `moderation_queue` | 120 / 60 s | Authorization-scoped moderation queue, case and copied-avatar reads |
| `moderation_action` | 60 / 3600 s | Case assignment, release, dismissal, and resolution |
| `push_subscription_management` | 20 / 3600 s | Web Push registration changes, unsubscribe, preference updates, and device revocation |
| `push_subscription_refresh` | 600 / 3600 s | Cheap early guard on subscribe; identical owner/endpoint/keys/login-session refreshes skip DNS and the management charge |

The complete variable list with current defaults is in `.env.example`.

## Why policies are environment-only

Rate limits are deployment security controls rather than ordinary application preferences. ChitChat therefore does not expose browser-admin mutation of these values in this milestone. This prevents a compromised Administrator session from weakening throttles and keeps changes reviewable in the deployment configuration.

Changing a value requires deploying the updated environment and restarting the PHP application workers. Existing fixed-window rows remain valid; the new maximum and window are applied on the next request.

## Observability

The Administrator system-status response includes:

- `security.rate_limit_policies`: the effective maximum and window for every policy;
- `security.rate_limit_decisions`: aggregate allowed/rejected totals and last-decision timestamps for policies that have been exercised;
- `security.rate_limit_rows`: the number of active identifier/window rows.

When the Prometheus endpoint is enabled, it exports:

```text
chitchat_rate_limit_decisions_total{policy="room_send",outcome="allowed"} 123
chitchat_rate_limit_decisions_total{policy="room_send",outcome="rejected"} 4
```

The `policy` label has a fixed application-defined vocabulary, so it does not create user-controlled metric cardinality. Search queries, report categories, moderation-case IDs, and free-text details are never labels or stored aggregate fields.

## Tuning guidance

- Increase limits only after checking rejected counters and confirming legitimate traffic is affected.
- Prefer increasing the maximum modestly before shortening a window.
- Keep registration, restoration, reports, uploads, step-up, exports, and administrative content access substantially tighter than ordinary message sends.
- Treat sudden increases in rejected login, restoration, step-up, report, moderation-action, inspection, or revision-review decisions as a security signal.
- Do not disable a policy by setting zero; zero is rejected at startup.

Rate limiting is defense in depth. It does not replace authorization, CSRF validation, block relationships, upload validation, privileged step-up, required reasons, search authorization, moderation evidence boundaries, or audit logging.

Policy Markdown preview has a dedicated `policy_preview` throttle: 30 attempts
per 60 seconds by default, configurable with `RATE_LIMIT_POLICY_PREVIEW_MAX_ATTEMPTS`
and `RATE_LIMIT_POLICY_PREVIEW_WINDOW_SECONDS`. It is checked after CSRF and
Super-Administrator authorization; preview does not require privileged step-up.

Password reset consumes its one-use challenge even on rejection or throttling. Its username/IP budgets and MFA assertion/recovery budgets are counted outside the password transaction, so failed completions cannot roll back abuse protection. Recovery challenge difficulty follows the effective registration proof-of-work setting, but recovery remains available when registration is disabled. Password-recovery keys are separate from MFA recovery codes.


Installation icons use separate actor budgets after role/CSRF/current step-up checks: application_icon_update (20 attempts/hour for Save and Reset) and application_icon_preview (60 attempts/hour for dry_run=1). Both use the usual RATE_LIMIT_<NAME>_MAX_ATTEMPTS and RATE_LIMIT_<NAME>_WINDOW_SECONDS overrides and 429 metadata. Preview accounts for attempts but writes no icon or audit. See [the icon contract](../api/installation-icon.md).

Installation themes use installation_theme_update (20 attempts/hour per actor, after the role, CSRF and current step-up checks) for uploading and removing a theme, refused packages included. Downloading the stored package isn't limited.

The sessions_management limit defaults to 60 attempts/hour/account, shared by revoke and revoke-others. Overrides: RATE_LIMIT_SESSIONS_MANAGEMENT_MAX_ATTEMPTS (1-600) and RATE_LIMIT_SESSIONS_MANAGEMENT_WINDOW_SECONDS (60-86400). Attempts survive mutation rollback. Standard HTTP 429, Retry-After and error.retry_after_seconds apply.
