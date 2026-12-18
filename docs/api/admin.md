# Administration API and browser console

Username prefix searches in user administration, room-invitation administration,
and direct-message inspection are case-insensitive and literal. For example,
`ann_` matches `ann_member`, not `annxmember`; input cannot supply SQL wildcards.
Existing role, visibility, pagination and result-limit rules still apply.

The browser administration console is served at `/admin.php`. It is an ordinary client of the versioned JSON API and does not bypass server-side authorization.

## Privilege boundaries

- Super-Administrators and Administrators may list users, inspect the audit log, kick, ban, unban, reset passwords, and manage global roles.
- Only a Super-Administrator may grant or revoke `super_admin` or manage another Super-Administrator.
- Administrators cannot change their own global roles. This prevents accidental self-lockout and avoids privilege changes from a session whose authority is being modified.
- Global-role changes increment the target account's session version and publish a targeted `forced_logout` event.
- Super-Administrators, Administrators, Chat Admins, and room owners may manage room settings, members, roles, and invitations.
- Global Moderators may moderate messages and broadcasts through the existing room APIs but do not receive room ownership controls.

All state-changing endpoints require the current `X-CSRF-Token` header.

Global-role replacement and administrator password reset additionally require active privileged step-up authentication. Current-password verification does not grant any role or bypass target-account restrictions; it only satisfies the recent-authentication requirement for a session already authorized to perform the action.

## Users

### `GET /api/v1/admin/users.php`

Requires Super-Administrator or Administrator.

Optional query parameters:

- `search`: case-insensitive username prefix, up to 32 supported username characters;
- `after_id`: ascending user-ID cursor;
- `limit`: 1-100, default 50.

Also accepts `POST` with the same parameters in a JSON body, which keeps the typed text out of the request address; see [Lookups that carry typed text](lookups.md).

The response includes roles, creation and last-login timestamps, and the current active ban when one exists. Each row also carries `upload_trust: {"steward": true|false|null, "provider": bool}` (#496). Stewards change the first with `POST /api/v1/moderation/upload-trust.php`; see [upload trust](upload-trust.md).

### `POST /api/v1/admin/roles.php`

Requires active privileged step-up.

```json
{
  "target_user_id": 17,
  "roles": ["admin", "chat_admin"]
}
```

The supplied role array replaces the complete global-role set. Supported values are:

- `super_admin`
- `admin`
- `chat_admin`
- `global_moderator`

The operation is transactional, audited, and invalidates active sessions for the target account. Missing or expired step-up returns `step_up_required` before any role is changed or role-change audit is written.

Existing account-control endpoints are used by the console:

- `POST /api/v1/admin/kick.php`
- `POST /api/v1/admin/ban.php`
- `POST /api/v1/admin/unban.php`
- `POST /api/v1/admin/reset-password.php`

`reset-password.php` requires active privileged step-up; a successful password verification and the later password reset create separate audit records. `kick.php`, `ban.php`, and `unban.php` do not: they are reversible and audited, and moderators use them from the chat. Only a Super-Administrator may act on an Administrator or another Super-Administrator, for all four actions and for role changes.

## Moderating in place

Moderators act from the chat: from **Delete** on a message and from the **Moderation** part of the profile card behind every name. Everything follows the ranks in [rooms.md](rooms.md) (`delete-message.php`), and only what would succeed is offered.

### What the card offers: `GET /api/v1/users/profile.php?user_id=7&room_id=42`

`profile.moderation` is `null` when the viewer may do nothing to this person (always for themselves). Otherwise:

```json
{
  "room": {
    "id": 42, "name": "General", "member_role": "member",
    "can_set_moderator": true, "can_remove": true, "can_mute": true,
    "mute": null, "can_transfer_ownership": true
  },
  "everywhere": {
    "can_kick": true, "can_ban": true, "can_mute": true, "can_open_administration": true,
    "ban": { "id": 3, "reason": "Spam", "expires_at": "2026-10-12T09:45:00+00:00" },
    "mute": null,
    "can_require_username_change": true, "username_change_required": false
  }
}
```

`room` is present only with `room_id`, for room managers and moderators of that room; `everywhere` only for Global Moderators and up (muting, requiring a new username) and Administrators and up (signing out, banning). `can_require_username_change` is false for guests and while a change is already required (`username_change_required`); see [Required username changes](username-change.md).

`room.can_transfer_ownership` (#302) says whether the viewer may make this person the room's owner now, after step-up. It uses the transfer's own rule, ignoring bans for viewers who can't see them; see [Offering the transfer](rooms.md#post-apiv1roomstransfer-ownershipphp). `room` is also present when this is the only thing on offer.

### Muting: `POST /api/v1/moderation/mute.php`

```json
{ "user_id": 7, "room_id": 42, "expires_at": "2026-10-05T10:45:00Z", "reason": "Cool down", "announce": true }
```

`room_id: null` mutes everywhere (Global Moderators and up), which also stops sending direct messages; a room mute needs a room owner, room moderator or global staff, and a higher rank. `expires_at: null` lasts until lifted. A muted person can sign in and read, but cannot post, edit, react, ping, upload or show as typing (`403 muted`). They get a `muted` notification with the reason; `rooms/list.php` reports `muted` per room and `session.php` reports `muted_everywhere`, so the message box can say why and until when. `announce` (room mutes only) posts a neutral system line in the room, such as "Alex was muted in this room for 1 hour.", without the reason or the moderator. A new mute in the same place replaces the current one. Audited as `moderation.mute`.

### Lifting a mute: `POST /api/v1/moderation/unmute.php`

`{ "mute_id": 5 }`, by anyone who could have set it. Audited as `moderation.unmute`.

### Telling the room

`ban.php` accepts `room_id` and `announce: true` to post "Alex was banned for 7 days." in that room (the moderator must be able to moderate it), and `rooms/remove-member.php` accepts `announce: true` to post "Alex was removed from this room.". Removing someone from a room also follows the ranks.

## Audit log

### `GET /api/v1/admin/audit.php`

Requires Super-Administrator or Administrator.

Optional query parameters:

- `before_id`: descending audit-ID cursor;
- `limit`: 1-100, default 50.

The response includes actor identity when still available, action, subject, recorded metadata, source IP address, and timestamp. Newest entries are returned first. Successful and failed privileged password verification appear as `auth.privileged_step_up_succeeded` and `auth.privileged_step_up_failed`; password values are never included.

## Room administration

Room administration requires a global room-management role (`super_admin`, `admin`, or `chat_admin`) or ownership of the selected room.

### `GET /api/v1/admin/rooms/snapshot.php?room_id=42`

Returns:

- the editable room object, with `can_take_ownership`: whether the viewer may make themselves the owner now, after step-up (for an administrator, also of a room they aren't in, under its minimum age);
- persistent members with room role, join timestamp, active connection count and `can_transfer_ownership` (false on the owner's own row);
- pending invitations and inviter identity.

Both flags (#302) use the transfer's own rule and can go stale; bans count only for viewers who can see them. See [Offering the transfer](rooms.md#post-apiv1roomstransfer-ownershipphp).

### `GET /api/v1/admin/rooms/search-users.php`

Required parameters:

- `room_id`;
- `search`, containing 2-32 supported username characters.

Also accepts `POST` with the same parameters in a JSON body, which keeps the typed text out of the request address; see [Lookups that carry typed text](lookups.md).

The result excludes current members and users who already have a pending invitation. This endpoint is room-scoped to avoid providing an unrestricted account directory to room owners.

### `POST /api/v1/admin/rooms/remove-member.php`

```json
{
  "room_id": 42,
  "target_user_id": 17
}
```

The immutable room owner cannot be removed. Removal also clears active presence leases for that room, emits a `presence_changed` invalidation, and writes an audit entry. It does not delete or ban the account.

### `POST /api/v1/admin/rooms/revoke-invitation.php`

```json
{
  "room_id": 42,
  "target_user_id": 17
}
```

Revokes one pending invitation and records the action in the audit log.

The console uses the existing room endpoints for settings, invitations, and member-role changes:

- `POST /api/v1/rooms/update.php`
- `POST /api/v1/rooms/invite.php`
- `POST /api/v1/rooms/role.php`

Room administration does not require privileged step-up in this milestone.

## Browser safety

The administration console constructs all account, room, and audit views with DOM nodes and `textContent`. Usernames, reasons, room information, and audit metadata are never inserted as HTML.

When a protected JSON POST returns `step_up_required`, the shared browser API layer opens an accessible current-password dialog, verifies through `POST /api/v1/step-up.php`, and retries the original action exactly once. Cancellation or failed verification leaves the original action unapplied.

## Stewarding data additions

The users endpoint also accepts:

- `filter=staff|banned|muted|closing`, or omit it for everyone. Staff means any
  global role; banned and muted mean a currently active restriction. Guests
  remain excluded. Existing member account-state inclusion is unchanged.
- `sort=id` (default, ascending ID) or `sort=last_sign_in` (most recent first,
  then descending ID for ties; never-signed-in accounts come last).
- `cursor`, the opaque `next_cursor` returned by a preceding page. It is bound
  to the normalized search, filter and sort; start a new page sequence after
  changing any of them. Invalid or mismatched cursors return 400
  `validation_error`.

The legacy `after_id` path remains available with the default ID order.
A nonzero `after_id` cannot be combined with `cursor` or `last_sign_in`.
`limit` remains 1–100. Keyset pagination does not freeze mutable sign-in times:
an account signing in during traversal can move relative to the current cursor.

Responses retain `users` and add:

```json
{
  "counts": {"all": 1284, "staff": 7, "banned": 3, "muted": 2, "closing": 1},
  "next_cursor": "opaque-token"
}
```

`next_cursor` is JSON null at the end. Counts respect `search` but ignore the
selected filter and pagination, including on an empty or exhausted page.
Counts and user rows come from one database statement snapshot. Restriction and
role details are batched within that statement, with no per-user PHP queries.

Each user retains the old fields and also includes:

- `active_ban`: null or `{reason, expires_at, starts_at, created_by:{id,username}}`.
  The starts_at field is the recorded start time; current API bans begin immediately.
  Revoked, expired and future bans do not count. This information
  stays restricted to the same Super-Administrator/Administrator access.
- `active_mute`: null or `{scope, room, expires_at, room_mute_count}`. Scope is
  `everywhere` or `room`; room is null or `{id,name}`. An active everywhere mute
  takes precedence. Otherwise the soonest-ending active room mute is selected,
  with permanent mutes last and ID as a deterministic tie-breaker.
  `room_mute_count` counts distinct currently muted rooms, excluding everywhere
  mutes. Lifted and expired mutes are excluded.
- `closing`: null or `{purge_at}`, the pending closure's scheduled finalization
  timestamp. Restored/active and finalized/closed accounts have null here.

### Account audit filtering

`GET /api/v1/admin/audit.php?user_id=N` limits the existing audit listing to rows
where N is the actor **or** the user subject (`subject_type="user"` and
`subject_id=N`). Matching metadata alone or another subject type's same numeric
ID does not qualify. `before_id`, ordering, limits, recorded metadata and
redaction behavior remain unchanged. No matching entries returns an empty list. Retained user-subject IDs still match after account removal;
a nonpositive ID returns 400 `validation_error`.

This does not grant audit access to Chat Admins, Global Moderators or room
moderators. Existing audit access remains Super-Administrator/Administrator
only. The filter does not add message evidence, report details or secrets to
the existing audit shape.

Client check: a `counts` object plus `next_cursor` in the authenticated users
response identifies the new directory contract; missing keys mean unknown/older
support. Account audit filtering ships with that contract. See also
[subject case filtering](moderation-reports.md#subject-history-filter).
