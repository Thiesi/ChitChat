# Lookups that carry typed text

Five lookups take what someone typed: a name, or the start of one. Each accepts two request forms, and a client should use the `POST` form whenever the server offers it.

| Lookup | Endpoint | Rate-limit policy |
| --- | --- | --- |
| People search for direct messages | [`/api/v1/direct-messages/users.php`](direct-messages.md#get-apiv1direct-messagesusersphp) | `direct_message_user_search` |
| @-mention completion | [`/api/v1/rooms/mentionable-users.php`](rooms.md#get-apiv1roomsmentionable-usersphproom_id42searchann_limit8) | `room_mentionable_user_search` |
| The user directory | [`/api/v1/admin/users.php`](admin.md#get-apiv1adminusersphp) | `admin_user_search` |
| Who can be invited to a room | [`/api/v1/admin/rooms/search-users.php`](admin.md#get-apiv1adminroomssearch-usersphp) | `room_invitable_user_search` |
| Direct-message inspection | [`/api/v1/admin/direct-messages/users.php`](direct-messages.md#get-apiv1admindirect-messagesusersphp) | `admin_direct_message_user_search` |

## Why there are two forms

A web server's access log usually records the whole request address. With `GET …?search=ann`, the typed text is in that address, so it ends up in the log next to the client's network address, for as long as the operator keeps the log.

ChitChat itself keeps none of it. Each lookup is a read with a bound parameter. The rate limit stores the policy name and a hash of the account, never the term, and nothing is written to the audit trail. [Message search](message-search.md) has always sent its term in a `POST` body for the same reason.

## The `POST` form

Servers that offer it say so in [`GET /api/v1/session.php`](session.md#application-and-capabilities): `capabilities.lookups_by_post` is `true`. It is available from `v3.26.0`.

```http
POST /api/v1/rooms/mentionable-users.php
Content-Type: application/json
X-CSRF-Token: <the session's token>

{"room_id": 42, "search": "ann_", "limit": 8}
```

- The body is a JSON object with the same parameter names as the query string, and the same rules for each.
- The values are typed: `room_id`, `limit` and `after_id` are JSON integers, and `search`, `filter`, `sort` and `cursor` are strings. `"42"` is not an integer here, and the answer is `400 validation_error`.
- An optional parameter may be left out or sent as `null`.
- Like every `POST`, it needs the `X-CSRF-Token` header. Without the session's token the answer is `403 csrf_failed`. The sign-in check comes first, so a signed-out client gets `401` from both forms.
- A body that isn't a JSON object gets `400 invalid_json`.
- A `POST` reads its body only. Parameters in its address are ignored.
- The response, the authorization and the rate limit are the same as for the `GET` form. Both forms count against the same policy.

The user directory's `next_cursor` is opaque, but it encodes the search it belongs to. Send it back in the body, not in the address.

## The `GET` form

`GET` with query parameters keeps working unchanged, so clients released before `v3.26.0` need no update. It needs no CSRF header.

A client that talks to servers of different versions checks the capability: with `lookups_by_post` missing or false, it uses `GET`. An older server answers a `POST` to these endpoints with `405 method_not_allowed`.

Any other method gets `405 method_not_allowed` with `Allow: GET, POST`.

## For operators

ChitChat's own web client uses the `POST` form from `v3.26.0`. Other clients may still send `GET …?search=…` until they are updated. To keep those out of the access log too, log requests without their query string; see the web server pages under [`docs/operations/`](../operations/).
