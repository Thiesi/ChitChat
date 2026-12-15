<?php

declare(strict_types=1);

/** @var ChitChat\Config $config */
$config = require dirname(__DIR__) . '/bootstrap/app.php';
$appName = htmlspecialchars(\ChitChat\Admin\ApplicationNameService::resolve($config), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?><!doctype html>
<html lang="en"<?= \ChitChat\Theme\ThemeSwitches::attributes(\ChitChat\Theme\ThemePresentation::current($config)) ?>>
<head>
  <meta charset="utf-8">
  <meta name="application-name" content="<?= $appName ?>">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="light dark">
  <script src="/assets/js/theme.js"></script>
  <meta name="description" content="<?= $appName ?> operational settings">
  <title>Operational settings · <?= $appName ?></title>
  <link rel="stylesheet" href="/assets/css/tokens.css">
  <?= \ChitChat\Theme\ThemeAssets::link(\ChitChat\Theme\ThemePresentation::current($config)) ?>
  <link rel="stylesheet" href="/assets/css/app.css">
<?= \ChitChat\View\HeadAssets::html(\ChitChat\InstallationIcon\IconService::resolve($config)) ?>
  <link rel="stylesheet" href="/assets/css/components.css">
  <link rel="stylesheet" href="/assets/css/admin.css">
  <link rel="stylesheet" href="/assets/css/rules.css">
  <link rel="stylesheet" href="/assets/css/admin-icon.css">
  <link rel="stylesheet" href="/assets/css/admin-theme.css">
  <link rel="stylesheet" href="/assets/css/totp.css">
  <link rel="stylesheet" href="/assets/css/shell.css">
  <link rel="stylesheet" href="/assets/css/stewarding.css">
  <link rel="stylesheet" href="/assets/css/auth.css">
</head>
<body>
  <div id="settings-loading" class="app-loading" role="status">Loading operational settings…</div>

  <?= \ChitChat\View\AppShell::open('stewarding', 'settings-shell', config: $config) ?>
  <main id="settings-shell" tabindex="-1" class="admin-shell settings-page hidden">
    <?= \ChitChat\View\StewardNav::html('operational_settings') ?>
    <header class="admin-header">
      <div>
        <p class="admin-eyebrow"><?= $appName ?></p>
        <h1>Operational settings</h1>
        <p id="settings-identity" class="admin-muted"></p>
      </div>
    </header>

    <section class="steward-notice" aria-labelledby="settings-notice-heading">
      <h2 id="settings-notice-heading">These settings apply to everyone on this server</h2>
      <p>A retention of <strong>0</strong> keeps data for good; any other number deletes older data when maintenance runs. Changes to access and retention ask for your password again and go in the audit log.</p>
    </section>
    <nav class="settings-sections" aria-label="Sections on this page">
      <ul>
        <li><a href="#settings-access">Access</a></li>
        <li><a href="#settings-appearance">Name and appearance</a></li>
        <li><a href="#settings-rules">Rules and help</a></li>
        <li><a href="#settings-data">Data and maintenance</a></li>
      </ul>
    </nav>
    <p id="settings-error" class="error-text" role="alert"></p>

    <section id="settings-access" class="settings-section" aria-labelledby="settings-access-heading" tabindex="-1">
      <h2 id="settings-access-heading">Access</h2>
      <p class="settings-lede">Who can get in, how they prove it, and the emergency switch.</p>
      <div class="settings-cards">
        <div class="settings-column">
          <form id="lockdown-form">
            <section class="admin-card form-stack lockdown-card" aria-labelledby="lockdown-heading">
              <h3 id="lockdown-heading">Maintenance lockdown</h3>
              <p id="lockdown-state" class="admin-muted" role="status"></p>
              <p class="admin-muted">
                While on, nobody can sign in, register, or restore an account, except Super-Administrators, who can always sign in to switch it off again.
                The message appears on the sign-in page and as a banner for everyone still signed in.
              </p>
              <div class="lockdown-fields">
                <label>Lockdown
                  <select id="lockdown-enabled">
                    <option value="0">Off</option>
                    <option value="1">On</option>
                  </select>
                </label>
                <label>Message <span class="optional-label">up to 500 characters; empty uses a default</span>
                  <textarea id="lockdown-message" maxlength="500" rows="3"></textarea>
                </label>
              </div>
              <label id="lockdown-sign-out-label" class="check-row">
                <input id="lockdown-sign-out" type="checkbox">
                Also sign out everyone except Super-Administrators now
              </label>
              <button id="save-lockdown" class="secondary-button" type="submit">Save lockdown</button>
            </section>
          </form>

          <form id="registration-protection-form">
            <section class="admin-card form-stack settings-fields">
              <h3>Registration protection</h3>
              <p class="admin-muted">
                Limits automated sign-ups without puzzles for people: a per-IP attempt limit, a minimum time to fill in the form,
                and a small proof-of-work task the browser solves in the background. Leave a field empty to use the server default.
              </p>
              <label>Registration attempts per IP <span id="rp-max-attempts-default" class="optional-label"></span>
                <input id="rp-max-attempts" type="number" min="1" max="100">
              </label>
              <label>Attempt window in seconds <span id="rp-window-default" class="optional-label"></span>
                <input id="rp-window" type="number" min="60" max="86400">
              </label>
              <label>Minimum form fill time in seconds <span id="rp-min-fill-default" class="optional-label"></span>
                <input id="rp-min-fill" type="number" min="0" max="60">
              </label>
              <label>Proof-of-work difficulty in bits <span id="rp-pow-bits-default" class="optional-label"></span>
                <input id="rp-pow-bits" type="number" min="0" max="22">
              </label>
              <p class="admin-muted">
                0 disables the fill-time check or the proof of work. Each additional bit doubles the browser's work;
                16 bits takes about a second on a typical device.
              </p>
              <p id="rp-effective" class="admin-muted"></p>
              <button id="save-registration-protection" class="secondary-button" type="submit">Save registration protection</button>
            </section>
          </form>
        </div>
        <div class="settings-column">
          <form id="access-form">
            <section class="admin-card form-stack">
              <h3 id="access-heading">Access</h3>
              <label>
                <span>Public registration</span>
                <select id="registration-enabled">
                  <option value="1">Enabled</option>
                  <option value="0">Disabled</option>
                </select>
              </label>
              <label>
                <span>Guest access</span>
                <select id="guest-access-enabled">
                  <option value="0">Disabled</option>
                  <option value="1">Enabled</option>
                </select>
              </label>
              <p class="admin-muted">
                Lets visitors look around without an account, in rooms that allow guests. Each visit is a numbered guest that ends after two idle hours or a day at most. Switching it off ends every visit.
              </p>
              <!-- #496: only trusted accounts may upload attachments or a profile picture. -->
              <label>
                <span>Uploads need trust</span>
                <select id="uploads-need-trust" aria-describedby="uploads-need-trust-note">
                  <option value="0">Disabled</option>
                  <option value="1">Enabled</option>
                </select>
              </label>
              <p id="uploads-need-trust-note" class="admin-muted">
                Only trusted accounts may then send attachments or upload a profile picture; everyone else still chats, and may still use their sign-in provider's picture. Accounts that exist when you switch it on keep uploading, unless a steward has already decided otherwise or their sign-in provider has withheld its upload grant. Accounts created later need a steward's trust under People, or a sign-in provider's upload grant.
              </p>
              <!-- #417: disabled, with its note, until the Play listing is public (android_app_available). -->
              <label>
                <span>Point members to ChitChat for Android</span>
                <select id="android-app-promotion" aria-describedby="android-app-promotion-note" disabled>
                  <option value="0">Disabled</option>
                  <option value="1">Enabled</option>
                </select>
              </label>
              <p id="android-app-promotion-note" class="admin-muted">
                Shows ChitChat for Android on Google Play on the sign-in page, and this server's address under You for typing into the app.
                <span id="android-app-unavailable">Available once ChitChat for Android is on Google Play.</span>
      <?php if ($config->nativeAndroidApps === []): ?>
                Passkeys and browser sign-in in the app also need <code>NATIVE_ANDROID_APPS</code> on the server; see <a href="https://github.com/Thiesi/ChitChat/blob/main/docs/operations/passkeys.md" target="_blank" rel="noopener noreferrer">Passkeys<span class="visually-hidden">, in a new tab</span></a>.
      <?php endif; ?>
              </p>
              <label>
                <span>Require MFA for administrative roles</span>
                <select id="admin-mfa-required">
                  <option value="0">Disabled</option>
                  <option value="1">Enabled</option>
                </select>
              </label>
              <p class="admin-muted">
                Applies to Super-Administrator, Administrator, Chat Administrator, and Global Moderator roles.
                Every currently assigned account must already have a passkey and an unused recovery code before this can be enabled.
              </p>
              <p id="access-error" class="error-text" role="alert"></p>
              <button id="save-access" class="secondary-button" type="submit">Save access</button>
            </section>
          </form>

          <!-- Super-Administrators only (#204): admin-totp.js shows this when the server answers. -->
          <section id="totp-settings" class="admin-card totp-settings" aria-labelledby="totp-heading" hidden>
            <h3 id="totp-heading">Authenticator apps</h3>
            <p>Members can use a six-digit code from an authenticator app as a second step when they sign in. Their app secrets are stored encrypted; this setting is about where the key that unlocks them is kept.</p>
            <p id="totp-mode" class="totp-mode"></p>
            <div id="totp-database" class="totp-database">
              <div class="totp-warning">
                <p><strong>Before you store the key inside ChitChat</strong></p>
                <p id="totp-warning"></p>
              </div>
              <label class="totp-switch"><input id="totp-database-key" type="checkbox"> Store the authenticator key inside ChitChat</label>
              <p id="totp-switch-note" class="admin-muted"></p>
            </div>
            <p id="totp-status" class="admin-muted" role="status" aria-live="polite"></p>
            <p id="totp-error" class="error-text" role="alert"></p>
          </section>
        </div>
      </div>
    </section>

    <section id="settings-appearance" class="settings-section" aria-labelledby="settings-appearance-heading" tabindex="-1">
      <h2 id="settings-appearance-heading">Name and appearance</h2>
      <p class="settings-lede">What people see in tabs, on home screens and on the sign-in page.</p>
      <div class="settings-cards">
        <div class="settings-column">
          <form id="application-name-form">
            <section class="admin-card form-stack">
              <h3>Application name</h3>
              <p class="admin-muted">
                The name this installation shows people: page titles and headings, passkey prompts, push notifications,
                and exports. Leave it empty to use the server default.
              </p>
              <label>Application name <span id="app-name-default" class="optional-label"></span>
                <input id="app-name" type="text" maxlength="64" autocomplete="off">
              </label>
              <!-- #429: shown once the server offers it; whether the signed-out pages say "on ChitChat" under the name. -->
              <label id="app-name-platform-field" class="check-row hidden">
                <input id="app-name-platform" type="checkbox">
                Say “on ChitChat” under the name on the sign-in pages
              </label>
              <button id="save-application-name" class="secondary-button" type="submit">Save application name</button>
            </section>
          </form>

          <!-- #429: the installation's own words on the sign-in page. admin-sign-in-description.js; shown once it loads. -->
          <form id="description-settings" class="admin-card form-stack description-settings" aria-labelledby="description-heading" novalidate hidden>
            <h3 id="description-heading">Sign-in description</h3>
            <p class="admin-muted">
              A few words for people who aren’t signed in: who runs this installation and what it’s for. Shown on the sign-in
              page, after the form. Plain text; leave a blank line between paragraphs. Leave it empty to show nothing.
            </p>
            <label for="description-lang">Language of the text</label>
            <select id="description-lang">
              <option value="en" lang="en">English</option>
              <option value="de" lang="de">Deutsch</option>
            </select>
            <label for="description-text">Description <span class="optional-label">optional, up to 1000 characters</span></label>
            <textarea id="description-text" rows="8" maxlength="1000" spellcheck="true" aria-describedby="description-count"></textarea>
            <p id="description-count" class="admin-muted"></p>
            <button id="description-save" class="secondary-button" type="submit">Save description</button>
            <p id="description-status" class="admin-muted" role="status" aria-live="polite"></p>
            <p id="description-error" class="error-text" role="alert"></p>
          </form>
        </div>
        <div class="settings-column">
          <!-- #211: the installation's own icon. Previews come from the server; nothing is saved until "Use this icon". -->
          <section id="icon-settings" class="admin-card icon-settings" aria-labelledby="icon-heading">
            <h3 id="icon-heading">Installation icon</h3>
            <p class="admin-muted">
              Shown in browser tabs, on home screens and when people install this as an app. Use the ChitChat icon, pick a
              ready-made one, or upload your own.
            </p>
            <p id="icon-unavailable" class="admin-muted hidden">Installation icon settings aren’t available on this server yet.</p>
            <div id="icon-load-error" class="icon-load-error hidden" role="alert">
              <p class="error-text">The icon settings couldn’t be loaded. Check your connection and try again.</p>
              <button id="icon-retry" class="secondary-button" type="button">Try again</button>
            </div>

            <div id="icon-body" class="icon-body hidden">
              <p id="icon-notice" class="icon-notice hidden" role="status"></p>
              <div class="icon-previews" id="icon-previews" data-mode="current">
                <p id="icon-preview-label" class="icon-preview-label">Current icon</p>
                <figure class="icon-figure">
                  <div class="icon-mask icon-mask-circle" data-icon-mask>
                    <img data-icon-variant="maskable" alt="" width="512" height="512">
                    <span class="icon-safe-ring" aria-hidden="true"></span>
                  </div>
                  <figcaption>Circle</figcaption>
                </figure>
                <figure class="icon-figure">
                  <div class="icon-mask icon-mask-rounded" data-icon-mask>
                    <img data-icon-variant="maskable" alt="" width="512" height="512">
                    <span class="icon-safe-ring" aria-hidden="true"></span>
                  </div>
                  <figcaption>Rounded square</figcaption>
                </figure>
                <figure class="icon-figure">
                  <div class="icon-home">
                    <img data-icon-variant="apple_touch" alt="" width="180" height="180">
                    <span class="icon-home-name" data-icon-name></span>
                  </div>
                  <figcaption>Home screen</figcaption>
                </figure>
                <figure class="icon-figure icon-figure-tabs">
                  <div class="icon-tab icon-tab-light"><img data-icon-variant="favicon" alt="" width="16" height="16"><span data-icon-name></span></div>
                  <div class="icon-tab icon-tab-dark"><img data-icon-variant="favicon" alt="" width="16" height="16"><span data-icon-name></span></div>
                  <figcaption>Browser tabs, actual size</figcaption>
                </figure>
              </div>
              <label class="check-row icon-ring-toggle">
                <input id="icon-safe-ring" type="checkbox">
                <span>Show the safe zone (the part every device keeps)</span>
              </label>
              <p id="icon-meta" class="admin-muted"></p>

              <form id="icon-form" class="icon-form">
                <!-- Ready-made icons (#226): the server's catalog, in its order; each keeps its own background. -->
                <fieldset id="icon-presets" class="icon-presets hidden">
                  <legend>Choose a ready-made icon</legend>
                  <div id="icon-preset-grid" class="icon-preset-grid"></div>
                </fieldset>
                <label id="icon-file-label" for="icon-file">
                  <span id="icon-file-title">Upload an image</span>
                  <input id="icon-file" type="file" accept="image/png,image/webp" aria-describedby="icon-file-help">
                </label>
                <p id="icon-file-help" class="admin-muted"></p>

                <fieldset id="icon-background-fieldset" class="icon-background" aria-describedby="icon-background-help">
                  <legend>Background</legend>
                  <p id="icon-background-help" class="admin-muted">Fills the space around your icon on home screens and in round app icons.</p>
                  <div class="icon-swatches">
                    <label class="icon-swatch"><input type="radio" name="icon-background" value="#14111C"><span class="icon-swatch-chip" data-swatch="night" aria-hidden="true"></span>Night</label>
                    <label class="icon-swatch"><input type="radio" name="icon-background" value="#FBF7F1"><span class="icon-swatch-chip" data-swatch="paper" aria-hidden="true"></span>Paper</label>
                    <label class="icon-swatch"><input type="radio" name="icon-background" value="custom">Custom</label>
                    <span class="icon-custom">
                      <input id="icon-color" type="color" aria-label="Custom background colour" value="#14111C">
                      <input id="icon-hex" type="text" inputmode="text" maxlength="7" spellcheck="false" autocomplete="off" aria-label="Custom background colour, as #RRGGBB" placeholder="#RRGGBB">
                    </span>
                  </div>
                </fieldset>

                <div class="icon-actions">
                  <button id="icon-use" class="primary-button hidden" type="submit">Use this icon</button>
                  <button id="icon-discard" class="secondary-button hidden" type="button">Choose another</button>
                  <button id="icon-save-background" class="secondary-button hidden" type="button">Save background</button>
                  <button id="icon-reset" class="secondary-button hidden" type="button">Use the ChitChat icon</button>
                </div>
                <p id="icon-status" class="admin-muted" role="status" aria-live="polite"></p>
                <p id="icon-error" class="error-text" role="alert"></p>
              </form>
            </div>
          </section>

          <!-- #242: the seasonal decoration on the sign-in page, chosen by hand (no date windows). admin-decoration.js. -->
          <section id="decoration-settings" class="admin-card form-stack decoration-settings" aria-labelledby="decoration-heading" hidden>
            <h3 id="decoration-heading">Sign-in decoration</h3>
            <p class="admin-muted">A seasonal drawing around the name on the sign-in page, for as long as you like. Only on the sign-in page; the icon itself never changes.</p>
            <label>Decoration
              <select id="decoration-select"></select>
            </label>
            <div class="decoration-preview" aria-hidden="true">
              <div class="auth-season" data-decoration-layer hidden></div>
              <span class="lockup lockup-horizontal">
                <span class="lockup-mark"><img id="decoration-preview-icon" src="<?= htmlspecialchars(\ChitChat\InstallationIcon\IconService::resolve($config)['mark_url'] ?? '/assets/app-icons/icon-192.png', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" alt="" width="48" height="48"></span>
                <?php // #429: the line under the name follows the sign-in page's lockup (Lockup::html). ?>
                <?php $signInPage = \ChitChat\View\SignInPageSettings::read($config); ?>
                <?php if ($signInPage['platform_line'] && \ChitChat\View\Lockup::showsPlatform($signInPage['name'])): ?>
                <span class="lockup-text"><span class="lockup-name"><?= $appName ?></span><span class="lockup-sub">on ChitChat</span></span>
                <?php else: ?>
                <span class="lockup-name"><?= $appName ?></span>
                <?php endif; ?>
              </span>
            </div>
            <button id="decoration-save" class="secondary-button" type="button">Save decoration</button>
            <p id="decoration-status" class="admin-muted" role="status" aria-live="polite"></p>
            <p id="decoration-error" class="error-text" role="alert"></p>
          </section>
        </div>
        <!-- #462 PR 5: the installation theme, across both columns (the owner-approved mock-up).
             admin-theme.js fills it; hidden until it loads. Package text only ever as textContent. -->
        <section id="theme-settings" class="admin-card theme-settings" aria-labelledby="theme-heading" hidden>
          <h3 id="theme-heading">Installation theme</h3>
          <div id="theme-load-error" class="theme-load-error hidden" role="alert">
            <p class="error-text">The theme settings couldn’t be loaded. Check your connection and try again.</p>
            <button id="theme-retry" class="secondary-button" type="button">Try again</button>
          </div>
          <div id="theme-none" class="theme-state hidden">
            <p class="admin-muted">Your own colours, type and shapes for everyone on this server, and optionally a header and a footer line that link to your site. Members can still pick one of the built-in schemes in Appearance.</p>
            <p class="theme-current">ChitChat’s built-in look (Lantern).</p>
          </div>
          <div id="theme-active" class="theme-state hidden">
            <div class="theme-identity">
              <p class="theme-name"><span id="theme-name" class="theme-name-text"></span> <span id="theme-version" class="theme-version"></span></p>
              <p id="theme-uploaded" class="admin-muted"></p>
              <p id="theme-about" class="theme-about"></p>
            </div>
            <div class="theme-summary">
              <section class="theme-summary-part" aria-labelledby="theme-colours-heading">
                <h4 id="theme-colours-heading">Colours <span id="theme-swatch-mode" class="theme-aside"></span></h4>
                <ul id="theme-swatches" class="theme-swatches"></ul>
              </section>
              <section id="theme-fonts-part" class="theme-summary-part" aria-labelledby="theme-fonts-heading">
                <h4 id="theme-fonts-heading">Fonts</h4>
                <dl id="theme-fonts" class="theme-fonts"></dl>
              </section>
              <section id="theme-adds-part" class="theme-summary-part" aria-labelledby="theme-adds-heading">
                <h4 id="theme-adds-heading">Also</h4>
                <ul id="theme-adds" class="theme-adds"></ul>
              </section>
            </div>
          </div>
          <div id="theme-unreadable" class="theme-note hidden" role="note">
            <p><strong>The stored theme couldn’t be read on this server, so everyone sees Lantern.</strong> Remove it, or upload it again.</p>
          </div>
          <div id="theme-unavailable" class="theme-note hidden" role="note"></div>
          <form id="theme-upload" class="theme-upload hidden" novalidate>
            <label for="theme-file">Upload a theme package
              <input id="theme-file" type="file" accept=".zip,application/zip" aria-describedby="theme-file-help">
            </label>
            <p id="theme-file-help" class="admin-muted">A ZIP of up to 4 MB with <span class="theme-code">theme.json</span> at the top, its fonts (WOFF2, each with its licence) and an optional mark. <a href="https://github.com/Thiesi/ChitChat/blob/main/INSTALL.md#installation-themes" target="_blank" rel="noopener noreferrer">How to build a theme package<span class="visually-hidden">, in a new tab</span></a></p>
            <div id="theme-problems" class="theme-problems hidden" role="alert">
              <p id="theme-problems-lead" class="error-text"></p>
              <ul id="theme-problem-list"></ul>
            </div>
            <button id="theme-upload-button" class="primary-button" type="submit">Upload and apply</button>
          </form>
          <div id="theme-actions" class="theme-actions hidden">
            <button id="theme-replace" class="secondary-button" type="button">Replace…</button>
            <input id="theme-replace-file" class="visually-hidden" type="file" accept=".zip,application/zip" tabindex="-1" aria-hidden="true">
            <a id="theme-download" class="secondary-button" href="/api/v1/admin/settings/theme/download.php">Download package</a>
            <button id="theme-remove" class="secondary-button" type="button">Remove theme</button>
          </div>
          <p id="theme-status" class="admin-muted" role="status" aria-live="polite"></p>
        </section>
      </div>
    </section>

    <section id="settings-rules" class="settings-section" aria-labelledby="settings-rules-heading" tabindex="-1">
      <h2 id="settings-rules-heading">Rules and help</h2>
      <p class="settings-lede">The documents people agree to, where accessibility problems are reported, and what search engines may index.</p>
      <div class="settings-cards">
        <section class="admin-card policies-card" aria-labelledby="policies-heading">
          <h3 id="policies-heading">Rules and legal documents</h3>
          <p class="admin-muted">
            Publish this installation's community rules, terms of service, privacy policy and legal notice. Write them here in
            Markdown, or link to a page you host elsewhere. People agree to the rules and the terms of service when they register
            or start a guest visit; the privacy policy and the legal notice are only linked.
          </p>
          <p id="policies-unavailable" class="admin-muted hidden">These settings aren't available on this server yet.</p>
    <?php
    // #429: every document can be hosted or linked. Only the rules and the privacy policy
    // have versions: members agree to rules again, or are told about privacy changes.
    $policyForms = [
        'rules' => [
            'title' => 'Community rules',
            'help' => 'Members agree to these when they register, and again when you mark a change as one they must agree to. Guests agree when they start a visit.',
            'path' => '/rules.php',
            'placeholder' => 'https://example.org/rules',
            'versioned' => true,
            'small' => 'Small fix (typo, wording): don’t ask anyone again',
            'material' => 'Members must agree again',
            'first' => 'Publishing asks every member to agree once.',
            'none' => 'Members will no longer be asked to agree to any rules.',
        ],
        'terms' => [
            'title' => 'Terms of service',
            'help' => 'Linked in every page footer. People agree to them when they register or start a guest visit. Changes aren’t announced, and nobody is asked to agree again.',
            'path' => '/terms.php',
            'placeholder' => 'https://example.org/terms',
            'versioned' => false,
            'none' => 'The terms of service will no longer be linked anywhere.',
        ],
        'privacy' => [
            'title' => 'Privacy policy',
            'help' => 'Linked on the sign-in page, at registration and in every page footer.',
            'path' => '/privacy.php',
            'placeholder' => 'https://example.org/privacy',
            'versioned' => true,
            'small' => 'Small fix (typo, wording): don’t tell anyone',
            'material' => 'Tell members about the change (a notification, nothing to agree to)',
            'first' => 'Publishing tells every member that a privacy policy is now available.',
            'none' => 'The privacy policy will no longer be linked anywhere.',
        ],
        'legal_notice' => [
            'title' => 'Legal notice',
            'help' => 'Who runs this installation, for example an imprint. Linked in every page footer.',
            'path' => '/legal-notice.php',
            'placeholder' => 'https://example.org/imprint',
            'versioned' => false,
            'none' => 'The legal notice will no longer be linked anywhere.',
        ],
    ];
    foreach ($policyForms as $kind => $form):
        $id = str_replace('_', '-', $kind);
    ?>
          <form class="policy-form form-stack" data-policy="<?= $kind ?>"<?= $form['versioned'] ? '' : ' data-unversioned' ?> novalidate>
            <fieldset class="policy-source">
              <legend class="policy-title"><?= $form['title'] ?></legend>
              <p class="admin-muted"><?= $form['help'] ?></p>
              <div class="policy-source-options">
                <label><input type="radio" name="<?= $id ?>-source" value="none"> None</label>
                <label><input type="radio" name="<?= $id ?>-source" value="hosted"> Write it here</label>
                <label><input type="radio" name="<?= $id ?>-source" value="external"> Link to another site</label>
              </div>
            </fieldset>
            <div class="policy-hosted hidden">
              <label for="<?= $id ?>-lang">Language of the text</label>
              <select id="<?= $id ?>-lang" class="policy-lang">
                <option value="en" lang="en">English</option>
                <option value="de" lang="de">Deutsch</option>
              </select>
              <div class="policy-text form-stack" data-text="main">
                <label for="<?= $id ?>-markdown">Text <span class="optional-label">Markdown: headings, lists, links, bold and italic</span></label>
                <textarea id="<?= $id ?>-markdown" class="policy-markdown" rows="14" spellcheck="true" aria-describedby="<?= $id ?>-size"></textarea>
                <p id="<?= $id ?>-size" class="policy-size admin-muted"></p>
                <div class="policy-preview-row">
                  <button class="secondary-button" type="button" data-policy-preview aria-expanded="false" aria-controls="<?= $id ?>-preview">Preview</button>
                </div>
                <div id="<?= $id ?>-preview" class="policy-preview policy-content hidden" aria-live="polite" tabindex="0" aria-label="Preview of the <?= strtolower($form['title']) ?>"></div>
              </div>
              <div class="policy-text form-stack" data-text="translation">
                <label for="<?= $id ?>-translation"><span class="policy-translation-name">German translation</span> <span class="optional-label">optional, shown after the text</span></label>
                <textarea id="<?= $id ?>-translation" class="policy-markdown" rows="8" spellcheck="true" aria-describedby="<?= $id ?>-translation-size"></textarea>
                <p id="<?= $id ?>-translation-size" class="policy-size admin-muted"></p>
                <div class="policy-preview-row">
                  <button class="secondary-button" type="button" data-policy-preview aria-expanded="false" aria-controls="<?= $id ?>-translation-preview">Preview translation</button>
                </div>
                <div id="<?= $id ?>-translation-preview" class="policy-preview policy-content hidden" aria-live="polite" tabindex="0" aria-label="Preview of the translation"></div>
              </div>
            </div>
            <div class="policy-external hidden">
              <label for="<?= $id ?>-url">Address of the page</label>
              <input id="<?= $id ?>-url" class="policy-url" type="url" inputmode="url" placeholder="<?= $form['placeholder'] ?>" autocomplete="off">
            </div>
            <p class="policy-meta admin-muted" data-path="<?= $form['path'] ?>"></p>
    <?php if ($form['versioned']): ?>
            <fieldset class="policy-change hidden">
              <legend>When you save a change</legend>
              <label><input type="radio" name="<?= $id ?>-material" value="0" checked> <?= $form['small'] ?></label>
              <label><input type="radio" name="<?= $id ?>-material" value="1"> <?= $form['material'] ?></label>
              <label class="policy-summary hidden">What changed <span class="optional-label">optional, shown to members</span>
                <input class="policy-summary-input" type="text" maxlength="200" autocomplete="off">
              </label>
            </fieldset>
            <p class="policy-first admin-muted hidden"><?= $form['first'] ?></p>
    <?php endif; ?>
            <p class="policy-none-warning hidden" role="status"><?= $form['none'] ?></p>
            <p class="error-text" role="alert"></p>
            <button class="secondary-button" type="submit">Save <?= strtolower($form['title']) ?></button>
          </form>
    <?php endforeach; ?>
        </section>

        <!-- #219: where "Report an accessibility problem" leads. admin-accessibility-feedback.js; shown once it loads. -->
        <form id="accessibility-feedback-settings" class="admin-card form-stack feedback-settings" aria-labelledby="feedback-heading" novalidate hidden>
          <h3 id="feedback-heading">Accessibility feedback</h3>
          <div class="feedback-choose">
            <p class="admin-muted">
              The sign-in screens and the You page offer “Report an accessibility problem”. Choose where it leads.
              If reports come to you, please pass problems with ChitChat itself on to the project.
            </p>
            <fieldset class="feedback-choices">
              <legend class="visually-hidden">Where the link leads</legend>
              <label><input type="radio" name="feedback-choice" value="project"> The ChitChat project (GitHub)</label>
              <label><input type="radio" name="feedback-choice" value="own"> My own address</label>
              <label><input type="radio" name="feedback-choice" value="off"> Don’t show a link</label>
            </fieldset>
          </div>
          <div class="feedback-result">
            <div id="feedback-own" class="feedback-own" hidden>
              <label for="feedback-url">Address <span class="optional-label">a web page starting with https:// or an email address starting with mailto:</span></label>
              <input id="feedback-url" type="text" inputmode="url" maxlength="2048" spellcheck="false" autocomplete="off" placeholder="https://example.org/accessibility" aria-describedby="feedback-error">
            </div>
            <p id="feedback-current" class="admin-muted"></p>
          </div>
          <p id="feedback-error" class="error-text" role="alert"></p>
          <p id="feedback-status" class="admin-muted" role="status" aria-live="polite"></p>
          <button id="feedback-save" class="secondary-button" type="submit">Save accessibility feedback</button>
        </form>

        <!-- #504: whether search engines may index the public pages; robots.txt and sitemap.xml
             follow it. admin-settings.js shows it when the server offers the setting. -->
        <form id="search-engines-form" class="admin-card form-stack search-engines-settings" aria-labelledby="search-engines-heading" novalidate hidden>
          <h3 id="search-engines-heading">Search engines</h3>
          <div class="search-engines-choose">
            <label>
              <span>The public pages</span>
              <select id="search-engines" aria-describedby="search-engines-note search-engines-unchosen search-engines-origin search-engines-origin-missing">
                <option id="search-engines-unchosen-option" value="" disabled>Not chosen yet</option>
                <option value="keep_out">Keep out of search engines</option>
                <option id="search-engines-index-option" value="index">Let search engines index them</option>
              </select>
            </label>
            <p id="search-engines-note" class="admin-muted">
              The public pages are the sign-in page and the documents published here: rules, terms, privacy policy and legal notice. Everything else, from chats and accounts to administration, always asks search engines not to index it.
            </p>
            <p id="search-engines-unchosen" class="admin-muted" hidden>
              Nobody has chosen yet, so the public pages may be indexed as before, without a robots.txt or sitemap. Once you choose, “Not chosen yet” goes away.
            </p>
            <p id="search-engines-origin" class="admin-muted" hidden>
              Letting search engines index them needs <code>APP_ORIGIN</code> on the server, for the sitemap’s addresses.
            </p>
            <!-- Chosen while APP_ORIGIN was set, and it's gone since: the setting can't work as saved. -->
            <div id="search-engines-origin-missing" class="theme-note" role="note" hidden>
              <p><strong><code>APP_ORIGIN</code> isn’t set on the server, so search engines are kept out for now.</strong> Every page asks not to be indexed and there’s no sitemap until it’s set again.</p>
            </div>
          </div>
          <div class="search-engines-pages">
            <label>Additional public pages <span class="optional-label">one path per line, at most 10</span>
              <textarea id="search-engine-extra-paths" rows="3" spellcheck="false" autocapitalize="off" autocomplete="off" aria-describedby="search-engine-extra-paths-note search-engine-extra-paths-noindex"></textarea>
            </label>
            <p id="search-engine-extra-paths-note" class="admin-muted">
              Pages your web server serves at this address beside ChitChat, such as <code>/about</code>. While search engines may index the public pages, the sitemap lists these too.
            </p>
            <p id="search-engine-extra-paths-noindex" class="admin-muted">
              ChitChat can’t mark them noindex: while search engines are kept out, robots.txt only asks crawlers to stay away, so mark them noindex on the web server if they must leave search results.
            </p>
          </div>
          <p id="search-engines-error" class="error-text" role="alert"></p>
          <button id="save-search-engines" class="secondary-button" type="submit">Save search engines</button>
        </form>
      </div>
    </section>

    <section id="settings-data" class="settings-section" aria-labelledby="settings-data-heading" tabindex="-1">
      <h2 id="settings-data-heading">Data and maintenance</h2>
      <p class="settings-lede">How long data is kept. One save for this whole section.</p>
      <form id="settings-form" class="settings-cards">
        <div class="settings-column">
          <section class="admin-card form-stack settings-fields">
            <h3>Content retention</h3>
            <label>Room messages in days <span class="optional-label">0 keeps permanently</span>
              <input id="room-retention" type="number" min="0" max="3650" required>
            </label>
            <label>Direct messages in days <span class="optional-label">0 keeps permanently</span>
              <input id="dm-retention" type="number" min="0" max="3650" required>
            </label>
            <label>Audit entries in days <span class="optional-label">0 keeps permanently</span>
              <input id="audit-retention" type="number" min="0" max="3650" required>
            </label>
            <label>Deleted rooms restorable for days <span class="optional-label">then removed permanently; 0 keeps them until restored</span>
              <input id="deleted-room-grace" type="number" min="0" max="3650" required>
            </label>
            <!-- #164: how long a name a moderator removed stays unavailable. -->
            <label id="username-reservation-field" hidden>Username reservation in days <span class="optional-label">How long a name a moderator removed stays unavailable after the person chooses a new one. 0 releases it at once. It’s always held while a change is pending.</span>
              <input id="username-reservation" type="number" min="0" max="3650" step="1">
            </label>
          </section>

          <section class="admin-card form-stack">
            <h3>Attachment cleanup</h3>
            <label>Deleted attachment files in days <span class="optional-label">0 keeps permanently</span>
              <input id="deleted-attachment-retention" type="number" min="0" max="3650" required>
            </label>
            <label>Orphan grace period in hours
              <input id="orphan-grace" type="number" min="1" max="720" required>
            </label>
          </section>
        </div>
        <div class="settings-column">
          <section class="admin-card form-stack">
            <h3>Operational ledgers</h3>
            <label>Realtime event retention in hours
              <input id="event-retention" type="number" min="1" max="8760" required>
            </label>
            <label>Login attempt retention in days
              <input id="login-retention" type="number" min="1" max="3650" required>
            </label>
          </section>

          <!-- #310/#312: shown when the server has them. -->
          <section id="health-checks" class="admin-card form-stack" hidden>
            <h3>Health checks</h3>
            <label id="backup-max-age-field" hidden>Backup maximum age, in hours <span class="optional-label">older than this counts as overdue. 0 turns the check off: use it if this server has no scheduled backups.</span>
              <input id="backup-max-age" type="number" min="0" max="720">
            </label>
            <div id="maintenance-max-age-field" class="form-stack" hidden>
              <label>Maintenance maximum age, in hours <span id="maintenance-max-age-hint" class="optional-label"></span>
                <input id="maintenance-max-age" type="number" min="1" max="720">
              </label>
              <div class="action-row"><button id="maintenance-max-age-default" class="secondary-button" type="button">Use the server default</button></div>
            </div>
          </section>
        </div>

        <section class="admin-card settings-apply" aria-label="Apply policy">
          <button id="save-settings" class="primary-button" type="submit">Save data and maintenance</button>
          <p id="settings-updated" class="admin-muted"></p>
          <p id="settings-save-error" class="error-text" role="alert"></p>
        </section>
      </form>
    </section>
    <?= \ChitChat\View\PoweredBy::html($config) ?>
  </main>
  <?= \ChitChat\View\AppShell::close() ?>

  <div id="toast-region" class="toast-region" aria-live="polite"></div>
  <script type="module" src="/assets/js/admin-settings.js"></script>
  <script type="module" src="/assets/js/admin-policies.js"></script>
  <script type="module" src="/assets/js/admin-icon.js"></script>
  <script type="module" src="/assets/js/admin-theme.js"></script>
  <script type="module" src="/assets/js/admin-totp.js"></script>
  <script type="module" src="/assets/js/admin-decoration.js"></script>
  <script type="module" src="/assets/js/admin-sign-in-description.js"></script>
  <script type="module" src="/assets/js/admin-accessibility-feedback.js"></script>
  <script type="module" src="/assets/js/shell.js"></script>
</body>
</html>
