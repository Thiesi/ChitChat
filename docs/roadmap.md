# ChitChat roadmap

**Project status: feature-complete.** `v2.0.0` was the final planned release. Every item this roadmap once listed as active work is now implemented, deliberately deferred, or postponed for the reasons stated in place below. Development has officially concluded and this document is now a historical record rather than a forward-looking plan: it will only be revisited to fix a bug discovered in the shipped surface, or to evaluate a specific, concretely proposed new feature — not to resume open-ended feature work. `v2.0.1` is one such bug-fix revisit, fixing findings from an independent post-release security review of authentication and WebAuthn, and `v2.0.2` is another, making the locked dependencies installable on PHP 8.2 and 8.3 and keeping the chat composer in view; neither adds a feature or changes anything below. `v2.1.0` evaluates and ships two specific, maintainer-requested features — registration bot protection and a full-width layout with a phone menu — `v2.2.0` adds an administrator-editable application name and a "Powered by ChitChat!" footer, `v2.3.0` adds a light theme, `v2.4.0` adds a composer emoji picker and a warmer interface, and `v3.0.0` is a usability release agreed with the maintainer as one plan (reworked navigation, profile pictures, unread markers, formatting, slash commands, a typing indicator, ignoring people, Google and Twitch sign-in, room deletion, and a maintenance lockdown), `v3.1.0` adds moderating in place and muting, `v3.2.0` adds optional guest access and creating rooms from Administration, `v3.2.1` tidies up the Operational settings page, `v3.3.0` adds API additions requested by the ChitChat Mobile Android client, `v3.4.0` adds installation rules, person reports, self-service password recovery and image previews for it, `v3.5.0` brings the Lantern look and rebuilt push notifications, `v3.6.0` adds installation icons and mobile sign-in, `v3.7.0` adds signed-in sessions, authenticator codes and the first redesign stages, `v3.8.0` adds the list and sign-in redesign stages, moderator-required username changes, icon presets and a seasonal sign-in decoration, `v3.9.0` adds an event-stream privacy fix, room ownership transfer and further redesign stages, `v3.10.0` adds reliable live updates, the stewardship redesign and push and backup health, `v3.11.0` stops room routes revealing private rooms, `v3.12.0` shows push and backup health in the web client and adds search in one room, `v3.13.0` completes the web redesign sweep, `v3.14.0` closes direct-message privacy gaps and adds accessibility feedback, `v3.15.0` brings the Lantern Next visual overhaul, `v3.15.1` is a bug-fix update on top of it, `v3.16.0` is a security update that also prepares pointing members to ChitChat for Android, `v3.17.0` lets an installation host its own legal notice and terms of service and describe itself on the sign-in page, `v3.18.0` adds sign-in with the NETWORK XXIII central login, `v3.19.0` adds navigation between the Stewarding pages and splits Operational settings into sections, and `v3.20.0` lays Operational settings out in two columns and serves the apple-touch icons from the installation icon, `v3.20.1` updates a certificate library for security advisories, `v3.20.2` makes the "@" mention badge readable in High contrast light, `v3.21.0` adds installation themes through the admin API, `v3.22.0` adds their card in Operational settings, `v3.22.1` fixes the page footer on phones, `v3.22.2` keeps members signed in for 30 days unused instead of PHP's accidental 24 minutes, `v3.23.0` ends unused sign-ins in the sign-in registry, with their push registrations, and `v3.24.0` lets uploads require a trusted account (off by default), with hooks and report counts for a sign-in provider's account system, none of them reopening any item below. See the [`v2.0.0` release notes](releases/v2.0.0.md) for what the final planned release covers, the [`v2.0.1`](releases/v2.0.1.md) and [`v2.0.2`](releases/v2.0.2.md) release notes for the bug-fix updates, and the [`v2.1.0`](releases/v2.1.0.md), [`v2.2.0`](releases/v2.2.0.md), [`v2.3.0`](releases/v2.3.0.md), and [`v2.4.0`](releases/v2.4.0.md) release notes for the maintenance releases, the [`v3.0.0` release notes](releases/v3.0.0.md) for the usability release, the [`v3.1.0` release notes](releases/v3.1.0.md) for moderating in place, the [`v3.2.0` release notes](releases/v3.2.0.md) for guest access, the [`v3.2.1` release notes](releases/v3.2.1.md) for the cosmetic update, the [`v3.3.0` release notes](releases/v3.3.0.md) for the native-client additions, the [`v3.4.0` release notes](releases/v3.4.0.md) for rules, reports, recovery and previews, the [`v3.5.0` release notes](releases/v3.5.0.md) for the Lantern look and push, the [`v3.6.0` release notes](releases/v3.6.0.md) for installation icons and mobile sign-in, the [`v3.7.0` release notes](releases/v3.7.0.md) for sessions, authenticator codes and the redesign, the [`v3.8.0` release notes](releases/v3.8.0.md) for the lists, sign-in screens and username changes, the [`v3.9.0` release notes](releases/v3.9.0.md) for the privacy fix, ownership transfer and the redesign, the [`v3.10.0` release notes](releases/v3.10.0.md) for reliable live updates, stewardship and health, the [`v3.11.0` release notes](releases/v3.11.0.md) for the private-room privacy fix, the [`v3.12.0` release notes](releases/v3.12.0.md) for health on System status and search in one room, the [`v3.13.0` release notes](releases/v3.13.0.md) for the completed redesign sweep, the [`v3.14.0` release notes](releases/v3.14.0.md) for privacy fixes and accessibility feedback, the [`v3.15.0` release notes](releases/v3.15.0.md) for the Lantern Next overhaul, the [`v3.15.1` release notes](releases/v3.15.1.md) for its bug fixes, the [`v3.16.0` release notes](releases/v3.16.0.md) for the security update and the Android preparation, the [`v3.17.0` release notes](releases/v3.17.0.md) for hosted legal documents and the sign-in description, the [`v3.18.0` release notes](releases/v3.18.0.md) for the NETWORK XXIII central login and the step-up rule, the [`v3.19.0` release notes](releases/v3.19.0.md) for the Stewarding navigation and the settings sections, and the [`v3.20.0` release notes](releases/v3.20.0.md) for the two-column settings and the apple-touch icons, the [`v3.20.1` release notes](releases/v3.20.1.md) for the security update, the [`v3.20.2` release notes](releases/v3.20.2.md) for the High contrast light fix, the [`v3.21.0` release notes](releases/v3.21.0.md) for installation themes, the [`v3.22.0` release notes](releases/v3.22.0.md) for their admin card, the [`v3.22.1` release notes](releases/v3.22.1.md) for the footer fix, the [`v3.22.2` release notes](releases/v3.22.2.md) for the session lifetime, the [`v3.23.0` release notes](releases/v3.23.0.md) for retiring unused sign-ins, and the [`v3.24.0` release notes](releases/v3.24.0.md) for upload trust.

This roadmap records the agreed direction after the stable `v1.2.0` release. It is directional rather than a promise of dates: security, privacy, data integrity, release safety, and operational simplicity take precedence over feature count.

## Guiding principles

- Keep the supported deployment understandable for a small self-hosted installation.
- Prefer explicit, auditable policy over hidden administrator capability.
- Preserve shared-conversation integrity when implementing user data controls.
- Re-evaluate authorization at read and action time rather than trusting browser state.
- Add horizontal complexity only when a measured deployment need justifies it.

## Stable foundation

### Release publication

**Status:** implemented in `v1.2.0`.

The protected manual workflow validates one exact `main` commit, required checks, version declarations, changelog and committed release notes before creating an immutable annotated tag and GitHub release.

### Security, throttling, backup and operations

**Status:** implemented in `v1.2.0`.

- Bounded deployment-configurable PostgreSQL-backed rate-limit policies and privacy-preserving aggregate counters.
- Supported manifest-bound PostgreSQL-plus-attachment backup, verification and staged restore commands.
- Release archive, upgrade, backup/restore and real Nginx/PHP-FPM SSE rehearsal.
- Administrator system status, optional Prometheus metrics, maintenance records and scheduled-operation examples.

### Account lifecycle and authentication

**Status:** implemented in `v1.2.0`.

- Step-up-protected account closure with a 14-day restoration period and maintenance-driven tombstoning.
- Optional password-first WebAuthn MFA with multiple passkeys and one-time recovery codes.
- Optional passkey-MFA enforcement for global administrative roles.
- Durable participant-facing privacy notifications for selected sensitive actions and policy changes.

### Accessibility and browser quality

**Status:** automated implementation complete. Verification is automated by the maintainer's decision (2026-11-09); there is no manual assistive-technology release gate. Reports from assistive-technology users are invited (see the [accessibility statement](accessibility.md)), and [`operations/accessibility-review.md`](operations/accessibility-review.md) is an optional checklist for anyone who wants to test.

The committed gates run axe-core, keyboard and accessibility-tree checks across Chromium, Firefox and WebKit, plus Chromium-only reflow, forced-colors and reduced-motion gates and selected screenshot regression. These checks do not claim a completed manual WCAG audit or real NVDA/VoiceOver sign-off.

## Post-v1.2 product work

### Authorization-aware participant message search

**Status:** implemented after `v1.2.0` as migration `0018_message_search.sql`.

- Search current, undeleted room and direct-message bodies using PostgreSQL full-text search.
- Enforce room discoverability, membership, invitation, minimum-age and DM-participant rules inside the query.
- Never search retained revision bodies.
- Send terms in a CSRF-protected request body and keep them out of ChitChat audits, rate-limit identifiers, aggregate metrics and URL history.
- Link results to the exact message through ordinary authorized history APIs.

### Participant reporting and moderation queue

**Status:** implemented after participant search as migration `0019_moderation_reports.sql`.

- Let a participant report one specific visible, undeleted room message or incoming direct message.
- Aggregate reports by canonical message while allowing each participant one report per case.
- Preserve immutable exact-message snapshots so later edits or ordinary message retention cannot erase active evidence.
- Restrict room owners and moderators to cases from rooms they currently moderate.
- Restrict DM cases to global moderation roles and expose only submitted snapshots, never surrounding private history.
- Support open, in-review, resolved and dismissed cases with explicit assignment and bounded outcome notes.
- Keep underlying deletion, warning, ban and account-control actions separate so they retain their own authorization and audit trails.
- Include an account's own submitted reports in personal-data export without disclosing other reports, queue assignments or private moderator notes.
- Retain active evidence independently of canonical messages, then bind closed evidence to the exact closure audit so configured audit retention also bounds the case.

### Replies and mentions

**Status:** implemented per [ADR 0004](architecture/0004-replies-and-mentions.md) as migration `0020_replies_mentions.sql` — reply storage/resolution, mention parsing/authorization/notifications, personal-data export, room/direct-message composer support (reply banner, quoted preview, authorization-aware mention highlighting, `@mention` autocomplete), and reply/mention support on attachment uploads.

- Store durable reply references by canonical message ID rather than copying a second authoritative body.
- Render an authorization-aware preview and a clear placeholder when the referenced message is unavailable, deleted or expired.
- Add `@username` mentions, plus room-scoped `@room`/`@here` broadcast mentions, only where the mentioned account (or, for a broadcast, each current room member) can access the conversation. Broadcast mentions are throttled by a dedicated rate-limit policy independent of ordinary message sending.
- Deliver durable in-app mention notifications without making realtime delivery a correctness requirement.
- Define edit, deletion, retention, export and moderation behavior before implementation.

### Reactions

**Status:** implemented per [ADR 0005](architecture/0005-reactions.md) as migration `0021_reactions.sql` — idempotent add/remove, authorization-scoped reactor identity, realtime delivery via `message_reaction_changed`, and a reaction bar in the room and direct-message clients.

- Use a deliberately small controlled emoji vocabulary.
- Make add/remove operations idempotent with at most one reaction of each kind per user and message.
- Expose aggregate counts without creating an unrestricted participant-discovery surface.
- Keep PostgreSQL authoritative and deliver realtime updates through the existing event system.
- Define behavior for deleted messages, blocked DM relationships, retention and account tombstoning.

### Notification preferences and optional Web Push

**Status:** implemented per [ADR 0006](architecture/0006-web-push.md) as migration `0022_web_push.sql` — subscriptions, per-category preferences, quiet hours, the `bin/dispatch-web-push` sweep, and a client subscribe/preferences section on the privacy-notifications page.

- Use a small controlled set of push-eligible notification kinds, reusing the existing privacy-safe `account_notifications` presentation text rather than a second payload path.
- Deliver push through a periodic operator-scheduled CLI sweep over undelivered notifications, not a request-time side effect or a new queue/Redis service.
- Support per-account quiet hours and a per-category mute for the one social/conversational notification kind; security/audit notifications remain non-optional short of removing all subscriptions.
- Keep push best-effort and non-authoritative; the durable in-app notification timeline remains the source of truth.

## Deliberately deferred

### End-to-end-encrypted direct messages

This would conflict with current server-side history, revision retention, reporting, moderation, export and administrative-inspection contracts. It requires a separately designed product mode rather than an incremental toggle.

### Horizontal scaling

The supported target remains one application server. Multi-node operation should begin only when measured capacity or availability requirements justify shared sessions, shared/object attachment storage, cross-node SSE wake-ups, maintenance leadership, deployment draining and migration coordination. Redis or another coordination service will not be added merely to advertise scalability.

### Optional OpenID Connect login

**Status:** postponed indefinitely, not ruled out.

Unlike the other entries in this section, this isn't blocked by a concrete technical conflict — it's postponed because its fit with the guiding principles above is genuinely unclear. An external identity provider is exactly the kind of horizontal complexity the guiding principles ask to justify with a measured deployment need rather than add speculatively, and it sits awkwardly next to "keep the supported deployment understandable for a small self-hosted installation": it would pull in a new external dependency and a second authentication path for installations that, by definition, are small enough not to need federated identity. If a real deployment need makes the case, the shape sketched below remains the starting point — external identity linked to local accounts, with ChitChat retaining local authorization, room roles, lifecycle rules and at least one local break-glass Super-Administrator — but nothing is scheduled against it.
