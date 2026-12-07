# Browser end-to-end testing

ChitChat uses Playwright to exercise the deployed browser interface against real PHP workers and PostgreSQL. The browser suite is separate from PHPUnit because it validates JavaScript modules, sessions, Server-Sent Events, multipart uploads, protected downloads, accessibility semantics, responsive layout, and interactions between multiple logged-in browser contexts.

## Covered journey

The same release journey runs in current Chromium, Firefox, and WebKit and verifies:

- hardened HTTP response headers and anonymous API rejection;
- first-account Super-Administrator bootstrap;
- room creation, discovery, joining, and presence;
- two-way realtime room messages and `/me` rendering;
- targeted `/ping` delivery;
- multipart attachment upload, realtime rendering, authorized download, and exact file content;
- direct-message privacy disclosure, user search, two-way history, and realtime delivery;
- administration and operational-settings access for the first Super-Administrator;
- disabling public registration and the anonymous browser hiding the registration interface;
- restoring registration at the end of the test.

Later feature work added its own dedicated journeys as separate spec files in the same suite, each following the same real-PHP/real-PostgreSQL approach: passkey MFA enrollment and login (`mfa-passkeys.spec.js`), direct-message attachments (`zz-dm-attachments.spec.js`), message editing and delete-for-everyone (`zzz-message-mutations.spec.js`), administrative revision review (`zzzz-message-revision-review.spec.js`), system status (`zzzzzz-system-status.spec.js`), privileged step-up (`zzzzzzz-privileged-step-up.spec.js`), personal-data export (`zzzzzzzz-personal-data-export.spec.js`), account closure and restoration (`zzzzzzzzz-account-closure.spec.js`), message search (`zzzzzzzzzz-message-search.spec.js`), moderation reports (`zzzzzzzzzzz-moderation-reports.spec.js`), replies/mentions (`zzzzzzzzzzzz-replies-mentions.spec.js`), and message reactions — aggregation, idempotent toggling, and realtime delivery on both room and direct messages (`zzzzzzzzzzzzz-reactions.spec.js`). Web Push currently has PHPUnit integration coverage but no dedicated browser journey.

The test uses separate browser contexts for the two accounts. Cookies, sessions, and realtime streams are therefore isolated in the same way as two independent browsers.

Chromium, Firefox, and WebKit run as separate CI jobs with separate PostgreSQL service containers and attachment directories. A failure in one engine does not cancel or contaminate another engine's run.

Each engine's suite is split into four parallel shards (`.github/workflows/browser-e2e.yml`, #469). Every shard is its own runner, with its own PostgreSQL service, Nginx and PHP-FPM, and a freshly migrated database, and runs `--shard=i/4` of the spec files. Playwright gives each shard a contiguous slice of the sorted files, so the `zz*` specs still run last within theirs. The release journey (`chitchat.spec.js`) runs in full first on every shard: with `CHITCHAT_E2E_JOURNEY_FIRST=1` it is its own `<engine>-journey` project that the engine project depends on, and Playwright runs dependencies on every shard. So each shard's journey still starts on an empty database and proves that the first registered account becomes the Super-Administrator, and the specs that sign in as its `RootE2E` and `MemberE2E` or use its General E2E room find them everywhere. Any other spec must bring its own data: it can't rely on something another file created, because that file may be in another shard. A shard left without tests passes (`--pass-with-no-tests`). The required checks keep their names: `browser (chromium)`, `browser (firefox)` and `browser-webkit` are small jobs that pass only when all four of their engine's shards passed. The shards themselves show as, for example, `chromium-shards / shard 2 of 4`.

## Accessibility layers

The browser suite keeps accessibility checks in separate layers because each catches a different class of regression.

### Structural cross-browser smoke checks

Chromium, Firefox, and WebKit validate document language and title, one visible main landmark and level-one heading, unique IDs, labelled visible form controls, named interactive elements and dialogs, keyboard-operated authentication tabs, and a visible focus indicator.

### axe-core semantic checks

Pinned Chromium runs `@axe-core/playwright` against signed-out authentication, account restoration, signed-in chat, direct messages, Account, and Notifications. The gate enables automated WCAG 2.0, 2.1, and 2.2 Level A/AA rule tags. A failure reports rule IDs, impact, help text, targets, and failure summaries.

This is intentionally one deterministic semantic gate rather than three engine-identical scans. The structural and functional journeys still run across all three engines.

### Reflow and user-preference checks

Pinned Chromium also validates:

- no document-level horizontal overflow at 640 CSS pixels, representing a 1280-pixel layout at approximately 200% zoom;
- no document-level horizontal overflow on core account/privacy surfaces at 320 CSS pixels;
- selected controls, primary actions, and focus indicators under forced-colors emulation;
- negligible animation and transition durations under `prefers-reduced-motion: reduce`.

Emulation cannot prove behavior with real browser zoom, Windows contrast themes, NVDA, or VoiceOver. The project does not test manually with assistive technology (see the [accessibility statement](../accessibility.md)); [`accessibility-review.md`](accessibility-review.md) is an optional checklist for people who do, and reports go through the Accessibility problem issue form.

## Targeted visual regression

### Presentation checks with fixed data

`presentation.spec.js` exercises the actual PHP templates and JavaScript with intercepted API responses. It checks both themes with axe-core, desktop and narrow layouts down to 320 CSS pixels, keyboard authentication tabs, replies, emoji, the mobile menu, empty conversations, long installation names, reduced motion, and forced-color focus. It writes review screenshots into the Playwright output directory and makes no database writes. These checks complement the real-backend journeys; they do not verify authentication, persistence, or realtime delivery.

`presentation-rules.spec.js` does the same for community rules and the privacy policy: agreeing at registration and guest start, the stale-version message, the dialog, banner and paused composer after a change (rooms and direct messages), external rules, the Account card, the administration card, and the page shown for an unpublished document. With nothing configured, it checks that registration and the footer stay exactly as before.

`presentation-report-person.spec.js` covers reporting a person: the profile card and direct-message header entries, room versus global context, the success step with ignore and block, already-reported and refused reports, message reports keeping their own wording, the phone bottom sheet, and person cases in the moderation queue with the blurred picture and person actions.

`presentation-recovery.spec.js` covers recovery keys and the self-service password reset: the key shown once after registration (copy, download, the required tick), the reset form with its generic failure and rate-limit copy, the second-factor continuation and its cancel, honest wording when a cancel or the final step gets no answer, creating and replacing a key in Account, and the nudge for accounts without one.

With the application server running, use:

```sh
npm run test:e2e -- tests/e2e/presentation.spec.js --project=chromium
```

The presentation specs mock every API call, so they need only PHP's built-in server, not PostgreSQL. Set `CHITCHAT_PHP_SERVER_PORT` and Playwright starts `php -S 127.0.0.1:<port> -t public` from the checkout for you, reuses a server already answering on that port, and stops the one it started when the run ends, even after failures:

```sh
CHITCHAT_PHP_SERVER_PORT=8091 npm run test:e2e -- tests/e2e/presentation.spec.js --project=chromium
```

Use one fixed port per checkout or worktree. Don't start `php -S` in the background by hand for these runs. On Windows several processes can bind the same port without an error, so hand-started servers pile up unnoticed. The variable is opt-in: unset, nothing changes, and CI and the real-server journeys keep using their own server at `CHITCHAT_BASE_URL`. If both are set, `CHITCHAT_BASE_URL` wins for page loads.

The lounge visual refresh includes reviewed authentication and Account baselines captured by the pinned Linux Chromium CI job. Windows presentation screenshots are not replacements for these Linux baselines.

### Linux screenshot baselines

Pinned Chromium on Linux compares three deliberately narrow screenshot baselines:

- signed-out authentication at 1280×900;
- the loaded Account page at 1280×900;
- the loaded Account page at 390×844.

The baselines protect critical typography, spacing, card, focus-independent, and responsive-layout states without snapshotting message timelines, timestamps, realtime indicators, or other frequently changing content. Animations and carets are disabled during capture. A small pixel-difference allowance absorbs antialiasing noise while still rejecting meaningful layout drift.

Snapshot files live beside the visual test in:

```text
tests/e2e/zzzzzzzzz-visual.spec.js-snapshots/
```

Do not regenerate baselines merely to make CI green. Review the received actual/diff images, confirm that the product change is intentional, and regenerate only with the pinned Playwright Chromium build on Linux:

```sh
npm run test:e2e -- tests/e2e/zzzzzzzzz-visual.spec.js \
  --project=chromium \
  --update-snapshots=all
```

Commit the changed PNGs together with the code or CSS change that justified them. Pull requests should explain the visible difference.

## Local prerequisites

Install PHP and Composer dependencies, migrate an empty test database, and install the locked Node dependencies:

```sh
composer install
composer migrate
npm ci
npx playwright install chromium firefox webkit
```

Use a disposable PostgreSQL database. The browser test creates accounts, rooms, messages, attachments, DMs, audit entries, policy changes, and visual-test accounts.

## Start the application

Each open SSE request occupies one PHP worker for approximately 25 seconds, including streams from pages a previous test already closed, and multi-user tests open several pages at once.

CI serves the suite through Nginx and PHP-FPM, as production does, with 32 PHP-FPM children. PHP-FPM hands each request to the next free child, so an SSE stream never delays another request. On Linux with `nginx` and `php-fpm` installed, the same setup is available locally (it uses `sudo` to start PHP-FPM and listens on `127.0.0.1:8080`):

```sh
mkdir -p /tmp/chitchat-uploads
chmod 700 /tmp/chitchat-uploads

export APP_ENV=test
export APP_DEBUG=1
export SESSION_COOKIE_SECURE=0
export ATTACHMENT_STORAGE_PATH=/tmp/chitchat-uploads

source tests/stabilization/nginx-php-fpm.sh
start_nginx_php_fpm /tmp/chitchat-server 32
```

Logs, including an Nginx access log with each request's duration, are written to `/tmp/chitchat-server/`.

The PHP development server also works, with enough workers that streams cannot occupy all of them:

```sh
PHP_CLI_SERVER_WORKERS=32 php -S 127.0.0.1:8080 -t public
```

It is less reliable for the suite. Each development-server worker accepts every pending connection at once and then serves them one after another. A request that arrives together with an SSE stream can therefore wait the stream's full 25 seconds even while other workers are idle.

Set the normal `DB_*` variables for the disposable test database in the same shell or `.env`.

## Run the suite

In another shell:

```sh
export CHITCHAT_BASE_URL=http://127.0.0.1:8080
npm run test:e2e
```

Run one browser explicitly with:

```sh
npm run test:e2e -- --project=chromium
npm run test:e2e -- --project=firefox
npm run test:e2e -- --project=webkit
```

Run only the deep accessibility or visual layer with:

```sh
npm run test:e2e -- tests/e2e/zzzzzzzz-accessibility-deep.spec.js --project=chromium
npm run test:e2e -- tests/e2e/zzzzzzzzz-visual.spec.js --project=chromium
```

For an interactive inspector:

```sh
npm run test:e2e:debug -- --project=chromium
```

The configuration uses one worker per browser project and runs tests serially, because each shard's journey builds on a fresh database. Do not run multiple projects against the same database concurrently outside the CI jobs.

## Failure diagnostics

CI retains these only when a browser job fails:

- the PHP development-server log;
- Playwright traces;
- actual, expected, and diff screenshots;
- videos;
- the HTML report.

Artifacts are named for the browser project and the shard, such as `browser-diagnostics-chromium-shard2of4`, and the traces of attempts that passed on retry as `browser-flaky-traces-webkit-shard1of4`. To refresh a baseline from CI's actual output, download the diagnostics artifact of the shard that ran the spec; the failing check's name tells you which one.

Open a trace locally with:

```sh
npx playwright show-trace test-results/<test-directory>/trace.zip
```

Browser failures should be fixed against the exact trace and server log. Do not merely increase timeouts or replace screenshot baselines unless the evidence proves the application behavior is correct and the expected result has intentionally changed.

## Scope

The release journeys and automated accessibility layers are regression gates, not a complete WCAG audit. They do not validate spoken phrasing, rotor or element-list usefulness, braille output, cognitive accessibility, real platform contrast themes, all user stylesheets, or every combination of zoom and font settings. Manual assistive-technology review remains an explicit release-quality activity rather than an implied result of green automation.
