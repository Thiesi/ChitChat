# Maintenance and retention

ChitChat keeps room messages, direct messages, and audit entries permanently by default. Retention changes are made by a Super-Administrator at `/admin-settings.php` and are audited.

A configured policy does not delete anything by itself. Cleanup occurs only when the maintenance command runs. The same command also finalizes account-closure requests whose fixed cooling-off deadline has passed.

## Dry run

Always inspect a dry run after changing retention:

```sh
composer maintenance:dry-run
```

The command prints JSON counts for each affected table, tracked or orphaned attachment files, and due account closures. A dry run acquires the same PostgreSQL advisory lock as destructive cleanup, but does not change retained application content, attachment files, moderation evidence, or account state.

Dry runs are recorded in `maintenance_runs`, but they do not satisfy the successful destructive-maintenance freshness check shown on `/admin-status.php`.

## Destructive cleanup

```sh
composer maintenance
```

The command:

1. records a running maintenance invocation;
2. acquires a PostgreSQL advisory lock so only one cleanup may run;
3. removes content older than the configured nonzero retention periods;
4. removes expired room-presence and SSE-connection leases;
5. removes expired or old realtime events, login attempts, and stale rate-limit rows;
6. removes signed-in session records retired (signed out or revoked) more than seven days ago (`retired_login_sessions`) and username reservations whose period has ended (`expired_username_reservations`);
7. commits database content cleanup;
8. removes attachment files whose database records were deleted;
9. removes opaque attachment files that are not referenced in PostgreSQL and are older than the configured orphan grace period;
10. once confirmed, retires sign-ins unused for `SESSION_IDLE_DAYS` days and deletes their push subscriptions (see [Idle sign-ins](#idle-sign-ins));
11. finalizes due account closures by tombstoning profile credentials and releasing original usernames;
12. writes the relevant maintenance and account-lifecycle audits;
13. records success or failure, duration, and the JSON result in `maintenance_runs`.

The result field `account_closures_finalized` is a count. In dry-run mode it reports closures currently due; in destructive mode it reports closures finalized during that invocation.

The result field `guests_ended` counts guest sessions that idled out (two hours without a request) or reached their 24-hour limit; their sessions already stopped working, and the cleanup closes the guest accounts, which keep their "Guest NNNN" names on past messages. `expired_guest_blocks` counts "Block guests from this connection" entries that ran out. Both report what is due in dry-run mode.

Database deletion occurs before physical file removal. A file-removal failure therefore leaves an unreferenced opaque file rather than a downloadable record without a file. The next maintenance run detects the file as an orphan and retries it.

The command exits with status `3` when one or more files could not be removed. Database cleanup and account finalization may still have succeeded; inspect the JSON report, `/admin-status.php`, and filesystem permissions before rerunning.

Operational maintenance-run rows are kept for 400 days. This small operational ledger is separate from the configurable audit retention policy.

## Idle sign-ins

A sign-in unused for `SESSION_IDLE_DAYS` days (default 30) ends in the sign-in registry ([signed-in sessions](../api/signed-in-sessions.md)). From that moment requests, the session list and push delivery treat it as ended. The maintenance command then retires it in the registry and deletes its push subscriptions. Each run first re-stamps the expiry of every sign-in that hasn't expired yet with the current `SESSION_IDLE_DAYS`, so a changed setting applies to every sign-in at the next run. Expiry is final: raising the setting never revives a sign-in that has already ended. It then retires those past their expiry, one account per transaction.

The scheduled command must see the same `SESSION_IDLE_DAYS` as the web server's PHP pool, because the sweep re-stamps with the value the command itself reads. If cron runs with a different environment or `.env`, the two disagree, and each sign-in's expiry flips between them.

The result fields:
- `idle_login_sessions`: sign-ins retired, or due in a dry run;
- `idle_login_push_subscriptions`: the push subscriptions deleted with them, or due in a dry run;
- `idle_login_sweep_confirmed`: whether the sweep runs at all.

**The sweep needs a one-time confirmation on an installation that existed before `v3.23.0`.** The upgrade gives every existing sign-in an expiry of 365 days after its last use, the setting's maximum, so the upgrade itself ends nobody's sign-in. A sign-in gets the real period at its next use or at the first confirmed sweep. The first confirmed run therefore retires every sign-in that has had no signed-in request for longer than `SESSION_IDLE_DAYS`, and deletes their push subscriptions. Many of those already stopped working when PHP deleted their sessions, but their devices still received notifications. Those whose PHP session survived could still be used until then.

Until it's confirmed, every run, scheduled or not, only reports the two counts and changes nothing, not even the expiries. Existing sign-ins keep the 365-day expiry until their next use. Sign-ins that do expire meanwhile are inert: they can't be used, aren't listed, and get no push. They stay bounded, because the 50-sign-in limit per account still counts them and retires the least recently used first. Maintenance prunes retired ones after seven days, as before. Confirm it once:

```sh
composer maintenance:dry-run          # read idle_login_sessions and idle_login_push_subscriptions
php bin/maintenance-cleanup --confirm-idle-login-sweep
```

The confirming run records the confirmation, with the counts it was given for, as the audit entry `maintenance.idle_login_sweep_confirmed`, and then sweeps. Every later run, including the scheduled one, sweeps by itself. Confirming again changes nothing. `--confirm-idle-login-sweep` cannot be combined with `--dry-run`. A new installation starts confirmed, because it has nothing to delete.

## Moderation-report evidence

A participant report stores an immutable snapshot of the exact reported message. This prevents a later edit or ordinary message-retention run from erasing evidence while a case remains open.

Retention follows two phases:

- `open` and `in_review` cases survive canonical room-message or direct-message deletion, including deletion caused by ordinary message retention;
- when a case becomes `resolved` or `dismissed`, it is transactionally linked to the exact `moderation.case_closed` audit entry;
- deletion of that closure audit entry cascades to the case and all submitted evidence snapshots.

Consequently, `audit_retention_days = 0` keeps closed moderation evidence permanently. A nonzero audit retention period deletes closed evidence when the closure audit reaches that age. Open evidence is deliberately not removed merely because an older report-submission audit expires.

This linkage is enforced in PostgreSQL with a deferred constraint trigger. A transaction cannot commit a closed case that lacks its closure-audit reference. Reopening a case after a new participant report clears the old link, so an earlier closure audit cannot delete a newly active case.

The moderation queue contains snapshots and bounded participant details, not attachment bytes or storage keys. Physical attachment retention continues to follow the attachment policies below.

## Account-closure finalization

An account becomes ineligible for restoration as soon as its 14-day deadline passes, even if maintenance has not run yet. The next destructive maintenance invocation:

- replaces the username with a generic `Closed account #<id>` label and a random internal canonical login name;
- replaces the password hash with an unusable random credential;
- clears birth date and last-login metadata;
- removes global roles, invitations, live leases, block preferences, and login-attempt rows tied to the old canonical username;
- retains shared messages, revisions, attachment evidence, open moderation evidence, room attribution, bans, and audits under their existing retention rules;
- releases the original username for registration by another account. Exception: if a moderator had required a new username and the account never chose one, the removed name stays reserved for `username_reservation_days` from finalization (see [Required username changes](../api/username-change.md)).

See [`../api/account.md`](../api/account.md) for the complete request, restoration, and retained-data contract.

## Suggested schedule

For a single-server installation, run cleanup daily as the same operating-system account that owns the attachment directory.

Ready-to-adapt systemd examples are provided in:

```text
deploy/systemd/chitchat-maintenance.service
deploy/systemd/chitchat-maintenance.timer
```

Copy them to `/etc/systemd/system/`, adapt the user, group, installation path, PHP path, and attachment `ReadWritePaths`, then enable the timer:

```sh
sudo systemctl daemon-reload
sudo systemctl enable --now chitchat-maintenance.timer
systemctl list-timers chitchat-maintenance.timer
```

The timer runs daily at approximately 03:15 with a randomized delay and uses `Persistent=true`, so a missed run is performed after the host returns.

On NetBSD with cron and rc.d, use the per-instance [`deploy/netbsd/crontab.example`](../../deploy/netbsd/crontab.example) described in [`netbsd-apache.md`](netbsd-apache.md#scheduled-jobs-cron). A plain cron equivalent elsewhere:

```cron
17 3 * * * cd /srv/chitchat && /usr/bin/php bin/maintenance-cleanup >> var/log/maintenance.log 2>&1
```

Do not run cleanup from multiple hosts. A database advisory lock prevents concurrent cleanup, but attachment storage must also be local to or consistently mounted on the host that performs cleanup.

The maintenance max age controls when the Administrator status page and Prometheus metrics consider destructive maintenance overdue. Set it in Operational settings › Health checks › **Maintenance maximum age, in hours** (`maintenance_max_age_hours`, 1–720). Until a value is saved there, or after **Use the server default**, `MAINTENANCE_MAX_AGE_HOURS` applies (26 hours, allowing a daily job modest scheduling delay). The saved setting supersedes it. System status shows which one applies: "(from the server environment)" or "(set in Operational settings)".

## Retention settings

- `room_message_retention_days`: `0` keeps room messages permanently.
- `direct_message_retention_days`: `0` keeps direct messages permanently.
- `audit_retention_days`: `0` keeps audit evidence and closed moderation cases permanently; nonzero values also bound closed moderation evidence from the closure time.
- `deleted_attachment_retention_days`: controls physical retention after moderator or author deletion; `0` keeps files permanently.
- `orphan_attachment_grace_hours`: protects files created shortly before a failed database transaction from immediate deletion.
- `realtime_event_retention_hours`: bounds the delivery ledger. Persistent message history is stored separately.
- `login_attempt_retention_days`: bounds authentication-throttle evidence.
- `username_reservation_days`: how long a username a moderator removed stays unclaimable after the account chose its new one (0–3650, default 365; `0` releases it as soon as the new name is chosen). It is always held while the change is pending. Expired reservations are removed by cleanup.
- `deleted_room_grace_days`: how long a deleted room stays restorable. After it, cleanup permanently removes the room with its messages, attachment files, memberships, invitations, and pings (reported as `purged_rooms`, each audited as `room.purged`); moderation cases keep their evidence. `0` keeps deleted rooms until they are restored.

Lowering a retention period can make a large amount of data, including closed moderation evidence, eligible on the next run. Take and verify a backup first.

## Request limits

Named PostgreSQL-backed request policies are documented in [`rate-limiting.md`](rate-limiting.md). Counters are shared by all PHP workers, and stale identifier/window rows are removed by maintenance after two days.

## Optional image backfill

The [bounded image-preview backfill](image-preview-backfill.md) is a separate operator command, serialized with cleanup. It is never automatically run by maintenance. Cleanup tracks original and rendition keys; attachment-row counts retain their meaning while tracked/removed-file counts include both.

## Native authentication staging

Migration 0049 adds short-lived native browser transactions. Maintenance reports
`native_auth_expired` and `native_auth_tombstones`: at most 1000 expired active
transactions and 1000 old terminal records per invocation. Expiry scrubs verified
proof, private picture bytes, callback code/error fields, bootstrap hashes and
return state. Terminal metadata is removed after one hour. Native requests also
check deadlines and live trust, so delayed cleanup cannot authorize an expired
code or continuation. Schedule maintenance regularly; repeated invocations drain
larger backlogs. Dry-run counts are read-only. See the [native API](../api/native-auth.md).