# Upload trust

An installation can let only **trusted** accounts upload files (#496). This is meant for installations with open sign-up, where nobody vets new accounts first. Everyone else can still chat; they just can't store a file of their own on the server.

The setting is **off by default**. An installation that doesn't switch it on sees no change.

## What needs trust

While **Uploads need trust** is on, an untrusted account is refused with `403 upload_trust_required` ("Uploading files needs a trusted account on this server.") by:

- `POST /api/v1/attachments/upload.php` (room attachments)
- `POST /api/v1/direct-messages/attachments/upload.php` (direct-message attachments)
- `POST /api/v1/account/avatar/upload.php` (uploading a profile picture)

It is refused before anything is stored. Everything else stays open to everyone, including downloads, removing your own profile picture, and **taking over your Google or Twitch picture** (those providers moderate their pictures): see [`account/avatar/import-save.php`](account.md#post-apiv1accountavatarimport-savephp). Guests never upload, whatever the setting.

## Who is trusted

An account is trusted if either of these holds (Super-Administrators always may upload, so no installation can lock out its last one):

- **a steward trusts it.** Stewards are Super-Administrators, Administrators, Chat Admins and Global Moderators. They use `POST /api/v1/moderation/upload-trust.php`, below, or **Manage** under People.
- **its sign-in provider grants uploads.** For the NETWORK XXIII central login, that is the `chitchat-uploads` grant in the ID token's `nx_services` claim. It is read with the same exact-type rules as the `chitchat` access grant. ChitChat syncs it from fresh claims at every sign-in, step-up, connection or restore with that provider, the app's included. A round trip refused for lack of the `chitchat` access grant still counts as an answer, and removes the upload trust. Google and Twitch pass no grants and never touch it.

Steward trust and provider trust are kept apart. Losing one leaves the other. Provider trust also goes when that provider account is disconnected: unlinked under Account (in the same transaction), or forgotten by the provider's hook (`bin/chitchat-oidc-forget`). Nothing could revoke it after that, so provider trust only ever counts while the account is still connected to a provider that passes grants. Connecting the account applies the connecting token's grant straight away.

### How fresh the provider's answer is

The grant is read from the provider's tokens; ChitChat doesn't ask the provider in between. Two windows are worth knowing:

- **A sign-up** takes the grant from the token of its own round trip. The person then has up to 10 minutes to choose a name. A grant withdrawn in those minutes arrives with the next sign-in, or with `bin/chitchat-revoke … chitchat-uploads`.
- **A round trip racing a revoke**: a sign-in whose token was issued just before `bin/chitchat-revoke` ran can sync the old grant just after it. The account tool can call the hook again a little later; it is safe to repeat.

### What switching the setting does

Steward trust has three states: **undecided**, **trusted** and **not trusted**.

| When | What happens |
| --- | --- |
| The upgrade | Nothing. Every account is undecided. |
| An account is created while the setting is **off** | It stays undecided. |
| An account is created while the setting is **on** | It starts **not trusted**. |
| The setting is switched **on** | Every undecided member account is decided, in the same transaction. An account connected to a provider that passes grants (NETWORK XXIII) gets its steward trust set to "not trusted", and **provider trust**, so a later loss of the provider's upload grant takes effect. The exception: if the provider has already answered for that account (a sign-in, sign-up, connection, disconnection or `bin/chitchat-revoke` said whether it holds the grant), that answer stands. Every other account becomes **trusted** by the steward who switched it on. One audit entry, `system.upload_trust_decided`, counts both (`provider_linked`, `steward_trusted`). |
| The setting is switched **off** | No trust changes. The gate just stops applying. |
| Switched **on again** | Only the accounts created while it was off are decided (they're undecided). Accounts from an earlier on-period, and anyone a steward stopped trusting, stay untrusted. |

So everyone with an account when the setting goes on can still upload, and nobody's "not trusted" is undone by switching.

The resulting states, while the setting is on:

| Steward | Provider | May upload |
| --- | --- | --- |
| trusted | either | yes |
| not trusted | grants uploads | yes |
| not trusted | doesn't | no |

While the setting is on, no member account is undecided: switching on decided them all, and new ones start "not trusted".

An account that is connected to both NETWORK XXIII and Google follows the provider rule. A sign-up through the central login takes the upload grant from its own token: the new account has provider trust from its creation (the same transaction), so it can upload in its first session. That holds for the app's sign-up too.

## Clients

### `session.php`: `uploads_allowed`

- `true`: may upload. Always `true` while the setting is off.
- `false`: signed in, but may not upload right now (or a guest). Hide the upload controls.
- `null`: signed out.

Show upload controls only when it is exactly `true`. An app that may meet an older server should treat a missing field as not allowed. `attachments` (the size, type and rate-limit policy) is unchanged and is not a permission.

### The event `uploads_allowed_changed`

A hint to re-read `session.php`. It is stored like other events, so a reconnect with `Last-Event-ID` replays it.

- **Targeted at the account**, `{"uploads_allowed": true|false}`, only when its effective permission actually changes: a steward grants or removes trust, a sign-in syncs the provider grant, or `bin/chitchat-revoke` removes it. Nothing says who changed it or why.
- **To every connection**, `{"uploads_allowed": null}`, when the setting is switched. Re-read `session.php` for your own value.

`403 upload_trust_required` stays the backstop: when it arrives, keep the draft and the chosen file, and re-read `session.php`.

## `POST /api/v1/moderation/upload-trust.php`

Body: `{"user_id": 7, "trusted": true}`. CSRF required, `moderation_action` rate limit. It answers:

```json
{"upload_trust": {"steward": true, "provider": false, "uploads_allowed": true}}
```

- Stewards only (`403 forbidden`). Only a Super-Administrator may act on an Administrator or another Super-Administrator (`403 forbidden`), the same rank rule as kicks, bans and mutes. Not on yourself (`409 own_upload_trust`). Not on a guest (`409 guest_upload_trust`). An unknown user gets `404 user_not_found`.
- It works whether or not the setting is on, so stewards can prepare.
- An actual change is audited as `moderation.upload_trust_changed` with `{"trusted": bool}`.

`GET /api/v1/admin/users.php` rows carry `upload_trust: {"steward": true|false|null, "provider": bool}`, where `null` means undecided.

## The setting

`uploads_need_trust` in [operational settings](system-settings.md): read with `GET /api/v1/admin/settings/get.php`, and change it by sending it to `POST /api/v1/admin/settings/update.php` (optional; Super-Administrators with step-up). Switching it is part of the `system.settings_updated` audit entry.

## `bin/chitchat-revoke <subject> <grant>`

For a sign-in provider's account system. The NETWORK XXIII account tool calls it with the account's `sub`:

- **`chitchat`** (access): every current ChitChat sign-in of the connected account ends, with its push subscriptions (registry reason `provider_revoked`). Their holders are asked to sign in again; they aren't told they were signed out from another device. Sign-ins still in flight end too: a second-factor step or an app sign-in that started before the revoke can't finish. **Nothing blocks the account**: only the time of the revoke is stored, and there is no session-version bump. The account tool also calls this to disable an account without removing the grant, and calls nothing to enable it again. A sign-in that starts afterwards works as usual once the central login lets it through again. Audited as `auth.provider_access_revoked` with the counts.
- **`chitchat-uploads`** (uploads): provider trust goes; steward trust stays. Audited as `auth.provider_upload_grant_revoked` when something changed, and the account gets `uploads_allowed_changed` if its permission changed.

Exit codes:

- `0`: done, or nothing to do (an unknown subject). Safe to repeat.
- `2`: bad arguments or an unknown grant; don't retry.
- `1`: anything else, such as configuration or the database; retry.

It prints the ChitChat account number, never the subject.

On a host with several instances, call each instance's hook with a **clean environment** (for example `env -i PATH=/usr/bin:/bin php /path/to/instance/bin/chitchat-revoke …`). ChitChat settings in the environment take precedence over the instance's `.env`, so variables inherited from the account tool or another instance could point the hook at the wrong database. The same goes for `bin/chitchat-oidc-forget`.
