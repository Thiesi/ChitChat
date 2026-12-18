# Nginx and PHP-FPM deployment

This configuration is the reference single-server deployment for ChitChat. CI starts a real Nginx process in front of PHP-FPM, registers an account through the proxy, opens the authenticated SSE stream, sends a room message through the same session, and requires the event to appear before the stream closes. That rehearsal detects response buffering, an undersized FPM pool, a retained PHP session lock, and common FastCGI path errors.

Use HTTPS in production. The example listens on plain HTTP only to show the application and SSE-specific directives.

Set `APP_ORIGIN=https://chat.example.org` in the protected application environment to the installation's
canonical public origin (scheme, host and optional port only). Behind TLS termination this keeps hosted
policy discovery and privacy-notification links on the correct public HTTPS origin, even when PHP does
not see `HTTPS=on`. Native clients such as CCM open these absolute links directly. An unset `APP_ORIGIN`
falls back to `OIDC_REDIRECT_ORIGIN`, then `WEBAUTHN_ORIGIN`, then the validated request Host and direct
HTTPS state. `X-Forwarded-*` headers never select the origin. This setting does not change the client-IP
architecture below. Production requires HTTPS; HTTP loopback is allowed only for development/tests.

## Do not add another proxy or CDN in front of this Nginx

ChitChat derives the client IP address from the TCP connection's `REMOTE_ADDR` only (`src/Http/Request.php::clientIp()`). It does not read or trust `X-Forwarded-For` or similar headers from any upstream, by design, since a client-supplied forwarding header cannot be trusted without an explicit, configured allowlist of trusted proxies, which ChitChat does not currently implement.

This means the Nginx instance described on this page must be the component that terminates the client's TCP connection. Putting anything else in front of it (a CDN, a load balancer, another reverse proxy, a cloud provider's edge network) will make every request's `REMOTE_ADDR` the address of that intermediary instead of the real client, which silently breaks several IP-based controls at once:

- the per-IP login and account-restoration throttles (`login_ip`, `account_restore_ip`) collapse onto the single intermediary address instead of separating real clients;
- the pending-MFA IP pin, the only control that ties a half-authenticated MFA session to a network location, becomes a no-op;
- every `userId|ip`-keyed rate limit collapses to one shared bucket;
- audit log entries record the intermediary's address rather than the actual client.

If a deployment genuinely needs an edge proxy or CDN in front of ChitChat's Nginx, that additional hop is out of scope for the currently supported architecture; see the [roadmap](../roadmap.md) on horizontal complexity being added only against a measured need, not speculatively.

## PHP-FPM pool

Use a dedicated pool and operating-system account. Capacity must include one worker for every open SSE request plus workers for ordinary API, upload, download, and page requests.

```ini
[chitchat]
listen = /run/php/chitchat.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660

user = chitchat
group = chitchat

pm = dynamic
pm.max_children = 32
pm.start_servers = 8
pm.min_spare_servers = 4
pm.max_spare_servers = 12
pm.max_requests = 500

clear_env = yes
catch_workers_output = yes
security.limit_extensions = .php
```

Provide ChitChat's environment through a protected service environment file, systemd unit, container environment, or explicit `env[...]` pool entries. Do not place database credentials in the Nginx configuration or below `public/`.

The SSE endpoint closes after approximately 25 seconds and reconnects. A deployment with 20 concurrently connected browser tabs therefore needs room for those 20 temporary SSE workers **in addition to** normal requests. Tune from measured concurrency rather than copying the example value blindly.

For a stream opened with `resume=settled`, two optional PostgreSQL role settings help: `idle_in_transaction_session_timeout` for roles other than the web sessions, and `pg_read_all_stats` when other database roles write events. See [`INSTALL.md`, Server-Sent Events](../../INSTALL.md#server-sent-events).

## Nginx server

```nginx
# In the http {} context, before this server block:
map $uri $chitchat_log_request {
    default $request;
    ~^/native-auth\.php$ "$request_method $uri $server_protocol";
    ~^/api/v1/native-auth/ "$request_method $uri $server_protocol";
    ~^/api/v1/oidc/callback\.php$ "$request_method $uri $server_protocol";
    # Lookups that clients older than v3.26.0 send as GET ...?search=... (#514).
    ~^/api/v1/(?:direct-messages/users|rooms/mentionable-users|admin/users|admin/rooms/search-users|admin/direct-messages/users)\.php$ "$request_method $uri $server_protocol";
}
log_format chitchat '$remote_addr [$time_local] "$chitchat_log_request" $status $body_bytes_sent $request_time';
server {
    listen 443 ssl http2;
    server_name chat.example.org;

    root /srv/chitchat/public;
    index index.php;
    access_log /var/log/nginx/chitchat-access.log chitchat;

    client_max_body_size 12m; # slightly above ATTACHMENT_MAX_BYTES

    # Existing operator-managed static declarations take precedence.
    location = /.well-known/assetlinks.json {
        default_type application/json;
        try_files $uri @chitchat_assetlinks;
    }

    location @chitchat_assetlinks {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root/assetlinks.php;
        fastcgi_param SCRIPT_NAME /assetlinks.php;
        fastcgi_pass unix:/run/php/chitchat.sock;
    }

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location = /api/v1/events/stream.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/chitchat.sock;

        fastcgi_buffering off;
        fastcgi_request_buffering off;
        fastcgi_cache off;
        fastcgi_read_timeout 60s;
        gzip off;
    }

    # Keep upstream error diagnostics from including the raw sensitive request.
    # The application records generic native failure classes in its protected log.
    location ~ ^/(native-auth\.php|api/v1/native-auth/.*|api/v1/oidc/callback\.php)$ {
        error_log /dev/null;
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/chitchat.sock;
        fastcgi_read_timeout 60s;
    }
    location ~ \.php$ {
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/chitchat.sock;
        fastcgi_read_timeout 60s;
    }

    location ~ /\. {
        deny all;
    }

    # Stylesheets and scripts: browsers keep them but revalidate on every use.
    location ~ ^/assets/(css|js)/ {
        add_header Cache-Control "no-cache";
        try_files $uri /index.php?$query_string;
    }
}
```

The exact SSE location must take precedence over the general PHP location. ChitChat also sends `X-Accel-Buffering: no`, but the explicit Nginx directives are retained because proxy behavior must not depend solely on an upstream response header.

**Stylesheets and scripts are revalidated.** With `Cache-Control: no-cache`, browsers keep `/assets/css/` and `/assets/js/` but check each file against its `ETag` before using it. After an upgrade, nobody runs old CSS or JavaScript with the new pages, and an unchanged file costs only a `304`. Without the header, browsers guess how long a file stays fresh and can reuse an old one for hours. Some details of the location:
- It's a regex placed after the dotfile deny, so that deny still wins. A `^~ /assets/` prefix would skip every regex location, the deny included.
- A missing file still gets ChitChat's own 404 page.
- An `add_header` in a location replaces every `add_header` the server block would otherwise pass down (HSTS, for example). If your server block sets headers that way, repeat them in this location.

**Search engines are ChitChat's to answer.** `/robots.txt` and `/sitemap.xml` reach ChitChat through `location /` and `try_files`, with no extra location. Don't add a `location` for them, a file in `public/`, or a server-wide `add_header X-Robots-Tag`; each would override the Search engines setting. See [Search engines](search-engines.md#the-web-server).

**Optional, a friendlier 404 for a missing `*.php` address.** Unknown paths already reach ChitChat through `try_files` and get its own "There's nothing here" page with status `404`. An address ending in `.php` that doesn't exist stops at `try_files $uri =404` and gets Nginx's plain page instead. To show ChitChat's page there too, add one line to the general PHP location:

```nginx
    location ~ \.php$ {
        try_files $uri =404;
        error_page 404 /not-found.php;
        # …the rest as above
    }
```

This only replaces Nginx's own 404 for a file that isn't there. ChitChat's API endpoints that answer `404` keep their JSON, because `fastcgi_intercept_errors` is off by default. Don't turn it on for this. A missing `/api/…` file then gets the HTML page, which is what it gets from Nginx today too. Apache has no equivalent that leaves API responses alone: a missing `*.php` there goes to PHP-FPM, and `ProxyErrorOverride` would replace the API's JSON errors as well. So on Apache, leave it as it is.

Do not add `proxy_buffering` directives to a FastCGI location; use `fastcgi_buffering off`. Do not enable gzip on the event stream. The upstream timeout must exceed the approximately 25-second stream lifetime.

## Typed names in the access log

Five lookups take what someone typed: people search, @-mention completion and three administration lookups. ChitChat's own pages send it in a `POST` body from `v3.26.0`, so it never reaches the access log. Clients released before that send `GET …?search=…`, which an access log that records the query string keeps. The example's `map` logs those five addresses without their query string, so it is left out for those clients too. Nginx's error log is separate: when the upstream fails, it can name the whole request address, so keep that log as short as you keep the access log. See [Lookups that carry typed text](../api/lookups.md) (#514).

## Native authentication log privacy

Keep the native location before the general PHP regex. Its access log uses the
query-redacting format above; its Nginx error log is suppressed because upstream
errors can include the original request URL. Protected application logs retain
generic native failure classes without codes, state, claims, verifier or cookie
values. Apply equivalent redaction to any additional logs, telemetry and request
capture. Never log request bodies or cookies for these endpoints. This is an
example and rehearsal change; it does not install or reload a deployed Nginx.

## Android credential association

The exact **/.well-known/assetlinks.json** location above bypasses the general
hidden-path deny for this document alone. It serves an existing static file
first and otherwise invokes **assetlinks.php** directly, without a redirect.
The dynamic response is JSON, public for 300 seconds, and opens no PHP session
or database. An operator-managed static file needs its own appropriate cache
policy and must stay consistent with **NATIVE_ANDROID_APPS**.

Deploy this mapping through the owner's normal Nginx configuration process;
the example and CI rehearsal do not install it. Verify HTTPS 200 with no
Location or Set-Cookie header on the RP ID's domain. If **WEBAUTHN_RP_ID** is
the parent of the chat hostname, that parent domain also needs the association;
the chat host alone does not establish it. Other hidden paths remain denied.
See [Android passkey trust](passkeys.md#android-credential-manager-trust).

## Verification

After deployment:

1. verify `/health.php` and `/ready.php` through Nginx;
2. sign in with two independent browser sessions;
3. confirm both show `Live`;
4. send room messages in both directions and confirm delivery without waiting for a reconnect;
5. leave one tab open longer than 25 seconds and confirm it reconnects;
6. upload and download a small allowed attachment;
7. inspect Nginx and PHP-FPM logs for premature upstream termination or exhausted workers.

A command-line buffering probe can open an authenticated stream with `curl -N`, send a unique room message from the same session, and require that text to appear within a few seconds. `tests/stabilization/rehearse-nginx-sse.sh` performs this automatically in CI.

## Security boundary

Only `/srv/chitchat/public` is the document root. The `.env` file, Composer metadata, `src/`, migrations, logs, PostgreSQL dumps, and attachment storage must remain outside it. Terminate TLS before issuing secure session cookies, set `SESSION_COOKIE_SECURE=1`, and preserve ChitChat's response security headers rather than replacing them with weaker values.


## Installation icon

Use the Super-Administrator Installation icon setting beside the installation name. Renditions are stored in the database and included in ordinary backups. GD with PNG/WebP is required to upload or preview; memory_limit >= 256M is recommended for 4000px sources. Existing try_files dispatch serves /favicon.ico, /apple-touch-icon.png and /apple-touch-icon-precomposed.png without a session, writable docroot or additional server rule. See [the icon contract](../api/installation-icon.md).

Legacy note: remove any hand-written icon Alias, static /favicon.ico or /apple-touch-icon*.png files, or proxy location overrides used with older releases before adopting the setting, since existing static files and explicit mappings take precedence.
