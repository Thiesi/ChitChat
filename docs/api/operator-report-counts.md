# Operator report counts

`GET /api/v1/operator/report-counts.php` (#497) tells a sign-in provider's account system how many different people recently reported one of its accounts in ChitChat. With open sign-up, that system can use the number to slow down or pause automatic sign-ups when reports pile up.

It returns **counts only**: no reporters, report categories, messages or other content.

## Switching it on

The endpoint exists only while `OPERATOR_API_TOKEN` is set in `.env`. The token must contain at least 32 printable ASCII characters, without spaces; use a long random secret and keep it out of the repository. While it's empty (or only whitespace), the endpoint answers `404` with no body, whatever the method.

`OPERATOR_API_PROVIDER` is required with the token. It names the one configured sign-in provider (for example `networkxxiii`) whose accounts the token may ask about; ChitChat refuses to start without it. The token can't be used to probe other providers' account IDs: Google's, for instance, are the same for every service, so a lookup would say who uses ChitChat.

To switch the provider off later, **remove `OPERATOR_API_TOKEN` (and `OPERATOR_API_PROVIDER`) first**, or in the same change. A token bound to a provider without client credentials is a configuration error, and ChitChat refuses to start.

**On Apache**, add `CGIPassAuth On` to the vhost's `<Directory>` block: Apache doesn't pass the `Authorization` header to PHP-FPM by default, so a correct token would get `401`. See [NetBSD with Apache](../operations/netbsd-apache.md).

## Request

```text
GET /api/v1/operator/report-counts.php?provider=networkxxiii&subject=<the provider's account ID>
Authorization: Bearer <OPERATOR_API_TOKEN>
```

- `provider`: must be `OPERATOR_API_PROVIDER`. Any other value, even another provider ChitChat knows, gets the same bare `404` as an endpoint that isn't switched on.
- `subject`: the provider's stable account identifier (the ID token's `sub`), 1 to 255 UTF-8 characters without control characters.
- The token is read **only** from the `Authorization: Bearer` header, never from the query string or a cookie. The scheme name is case-insensitive; the token is compared in constant time.
- If a correct token is answered with `401`, check that the web server passes the `Authorization` header through to PHP (on Apache: `CGIPassAuth On`).

The request starts no session and sets no cookie.

## Response

```json
{
  "subject_known": true,
  "distinct_reporters": {"last_24_hours": 2, "last_7_days": 5},
  "guest_reporters": {"last_24_hours": 0, "last_7_days": 1}
}
```

- `subject_known`: whether a ChitChat account is connected to that provider account right now. If not, every count is `0`.
- `distinct_reporters`: how many different **accounts** reported the account, or one of its room or direct messages, in the last 24 hours and the last 7 days. One account reporting several messages counts once. An account that has closed since still counts.
- `guest_reporters`: the same for **guests**, counted separately. Guest visits are cheap to start, so weigh these lower than `distinct_reporters`.
- **Every report counts, whatever happened to it afterwards.** Reports that a moderator dismissed or closed as "no violation" still count, so the number works before anyone has looked at the reports. One exception: a closed case (resolved or dismissed) is deleted together with its reports when its closure audit entry passes the audit retention (`audit_retention_days` in the operational settings). With a short audit retention, older closed cases drop out of the 7-day count.

### Known, then unknown

`subject_known` turns `false` once that provider account is no longer connected to a ChitChat account. That happens when the person disconnects it under Account, when the provider's forget hook (`bin/chitchat-oidc-forget`) runs, or when the account's closure is final. The reports stay in ChitChat, but this endpoint can no longer tie them to the provider account, and it keeps no history of connections. So a subject that was known and becomes unknown is itself worth noticing on your side.

The response carries `Cache-Control: no-store`.

## Errors

| Status | Code | When |
| ---: | --- | --- |
| 404 | (no body) | `OPERATOR_API_TOKEN` is not set (any method), or, with a valid token, `provider` isn't `OPERATOR_API_PROVIDER` |
| 401 | `unauthorized` | The `Authorization` header is missing or the token is wrong (a session cookie doesn't count) |
| 400 | `validation_error` | `subject` is missing, too long, not valid UTF-8 or has control characters |
| 405 | `method_not_allowed` | Anything but `GET` |
| 429 | `rate_limited` | More than the `operator_report_counts` limit from one IP address (default 600 per 600 seconds; see [rate limiting](../operations/rate-limiting.md)). Failed attempts count too. |

## Privacy

This sends an aggregate number about an account to the sign-in provider's account system: how many people reported it in the last day and week. No reports, names or content are shared. Mention it in the installation's privacy notice if you switch the endpoint on.

Each request is not audited. The account identifier appears in the web server's access log as part of the request line.
