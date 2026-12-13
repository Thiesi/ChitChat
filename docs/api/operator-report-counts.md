# Operator report counts

`GET /api/v1/operator/report-counts.php` (#497) tells a sign-in provider's account system how many different people recently reported one of its accounts in ChitChat. With open sign-up, that system can use the number to slow down or pause automatic sign-ups when reports pile up.

It returns **counts only**: no reporters, report categories, messages or other content.

## Switching it on

The endpoint exists only while `OPERATOR_API_TOKEN` is set in `.env`. The token must contain at least 32 characters; use a long random secret and keep it out of the repository. While it's empty, the endpoint answers `404` with no body.

## Request

```text
GET /api/v1/operator/report-counts.php?provider=networkxxiii&subject=<the provider's account ID>
Authorization: Bearer <OPERATOR_API_TOKEN>
```

- `provider`: a sign-in provider ChitChat knows (`google`, `twitch` or `networkxxiii`).
- `subject`: the provider's stable account identifier (the ID token's `sub`), 1 to 255 characters.
- The token is read **only** from the `Authorization: Bearer` header, never from the query string. It is compared in constant time.
- If a correct token is answered with `401`, check that the web server passes the `Authorization` header through to PHP.

The request starts no session and sets no cookie.

## Response

```json
{"subject_known": true, "distinct_reporters": {"last_24_hours": 2, "last_7_days": 5}}
```

- `subject_known`: whether a ChitChat account is connected to that provider account. If not, both counts are `0`.
- `distinct_reporters`: how many different people reported the account, or one of its room or direct messages, in the last 24 hours and the last 7 days. One person reporting several messages counts once.
- **Every report counts, whatever happened to it afterwards.** Reports that a moderator dismissed or closed as "no violation" still count, so the number works before anyone has looked at the reports.

The response carries `Cache-Control: no-store`.

## Errors

| Status | Code | When |
| ---: | --- | --- |
| 404 | (no body) | `OPERATOR_API_TOKEN` is not set |
| 401 | `unauthorized` | The `Authorization` header is missing or the token is wrong |
| 400 | `validation_error` | `provider` is unknown, or `subject` is missing, too long or has control characters |
| 405 | `method_not_allowed` | Anything but `GET` |
| 429 | `rate_limited` | More than the `operator_report_counts` limit from one IP address (default 600 per 600 seconds; see [rate limiting](../operations/rate-limiting.md)). Failed attempts count too. |

## Privacy

This sends an aggregate number about an account to the sign-in provider's account system: how many people reported it in the last day and week. No reports, names or content are shared. Mention it in the installation's privacy notice if you switch the endpoint on.

Each request is not audited. The account identifier appears in the web server's access log as part of the request line.
