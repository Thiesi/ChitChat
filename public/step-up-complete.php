<?php

declare(strict_types=1);

/** @var ChitChat\Config $config */
$config = require dirname(__DIR__) . '/bootstrap/app.php';
$appName = htmlspecialchars(\ChitChat\Admin\ApplicationNameService::resolve($config), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?><!doctype html>
<html lang="en"<?= \ChitChat\Theme\ThemeSwitches::attributes(\ChitChat\Theme\ThemePresentation::current($config)) ?>>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="light dark">
  <meta name="robots" content="noindex">
  <script src="/assets/js/theme.js"></script>
  <title>Confirming · <?= $appName ?></title>
  <link rel="stylesheet" href="/assets/css/tokens.css">
  <?= \ChitChat\Theme\ThemeAssets::link(\ChitChat\Theme\ThemePresentation::current($config)) ?>
  <link rel="stylesheet" href="/assets/css/app.css">
<?= \ChitChat\View\HeadAssets::html(\ChitChat\InstallationIcon\IconService::resolve($config)) ?>
  <link rel="stylesheet" href="/assets/css/components.css">
  <link rel="stylesheet" href="/assets/css/auth.css">
</head>
<body>
  <?= \ChitChat\View\ThemeChrome::parentBar(\ChitChat\Theme\ThemePresentation::current($config)) ?>
  <!-- #422: the sign-in pages size their layout to the text (auth.css: .auth-frame). -->
  <div class="auth-frame">
  <main class="auth-shell auth-shell-single">
    <?= \ChitChat\View\Lockup::html($config, 'step-up-complete-brand', horizontal: true) ?>
    <section class="auth-card" aria-labelledby="step-up-complete-title">
      <h2 id="step-up-complete-title" class="auth-greeting">Confirming with your provider</h2>
      <p id="step-up-complete-status" role="status" aria-live="polite">Confirming…</p>
      <p id="step-up-complete-error" class="error-text" role="alert"></p>
      <p>You can close this window and return to <?= $appName ?>.</p>
    </section>
  </main>
  </div>
  <script type="module" src="/assets/js/step-up-complete.js"></script>
</body>
</html>
