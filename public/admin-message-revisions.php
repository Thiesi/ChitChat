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
  <meta name="description" content="<?= $appName ?> administrative message revision review">
  <title>Revision review · <?= $appName ?></title>
  <link rel="stylesheet" href="/assets/css/tokens.css">
  <?= \ChitChat\Theme\ThemeAssets::link(\ChitChat\Theme\ThemePresentation::current($config)) ?>
  <link rel="stylesheet" href="/assets/css/app.css">
<?= \ChitChat\View\HeadAssets::html(\ChitChat\InstallationIcon\IconService::resolve($config)) ?>
  <link rel="stylesheet" href="/assets/css/components.css">
  <link rel="stylesheet" href="/assets/css/admin.css">
  <link rel="stylesheet" href="/assets/css/message-revision-review.css">
  <link rel="stylesheet" href="/assets/css/shell.css">
  <link rel="stylesheet" href="/assets/css/stewarding.css">
</head>
<body>
  <div id="revision-review-loading" class="app-loading" role="status">Loading revision-review controls…</div>

  <?= \ChitChat\View\AppShell::open('stewarding', 'revision-review-shell', config: $config) ?>
  <main id="revision-review-shell" tabindex="-1" class="revision-review-shell hidden">
    <?= \ChitChat\View\StewardNav::html('revision_review') ?>
    <header class="admin-header">
      <div>
        <p class="admin-eyebrow"><?= $appName ?></p>
        <h1>Message revision review</h1>
        <p id="revision-review-identity" class="admin-muted"></p>
      </div>
    </header>

    <section class="steward-notice" aria-labelledby="revision-review-warning-heading">
      <h2 id="revision-review-warning-heading">This shows earlier versions of a message, which its participants can’t see</h2>
      <p>You confirm your password first. Every review goes in the audit log: who you are, your IP address, the message, your reason, and which versions were shown. Earlier text and your password are never copied into the log.</p>
      <p><?= $appName ?> doesn’t tell the participants, so say in your privacy policy that reviews can happen.</p>
    </section>

    <p id="revision-review-error" class="error-text" role="alert"></p>

    <form id="revision-review-form" class="revision-review-form">
      <label>
        Message kind
        <select id="revision-review-kind" required>
          <option value="room">Room message</option>
          <option value="direct">Direct message</option>
        </select>
      </label>
      <label>
        Message ID
        <input id="revision-review-message-id" type="number" min="1" step="1" inputmode="numeric" required>
      </label>
      <label class="full-width">
        Review reason
        <textarea id="revision-review-reason" minlength="10" maxlength="500" rows="4" placeholder="State the incident, complaint, legal, safety, or moderation reason for reviewing historical content." required></textarea>
      </label>
      <button id="revision-review-submit" class="danger-button full-width" type="submit">Review revisions and write audit record</button>
    </form>

    <section id="revision-review-results" class="revision-review-results hidden" aria-labelledby="revision-review-results-heading">
      <header class="revision-review-results-header">
        <div>
          <h2 id="revision-review-results-heading">Retained revision history</h2>
          <p id="revision-review-summary" class="admin-muted"></p>
        </div>
      </header>
      <dl id="revision-review-context" class="revision-review-context"></dl>
      <div id="revision-review-list" class="revision-review-list" aria-live="polite"></div>
    </section>
    <?= \ChitChat\View\PoweredBy::html($config) ?>
  </main>
  <?= \ChitChat\View\AppShell::close() ?>

  <div id="toast-region" class="toast-region" aria-live="polite"></div>
  <script type="module" src="/assets/js/admin-message-revisions.js"></script>
  <script type="module" src="/assets/js/shell.js"></script>
</body>
</html>
