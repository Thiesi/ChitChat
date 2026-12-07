<?php

declare(strict_types=1);

// The installation theme's license (#462), keyed by revision. Never starts a session.
/** @var ChitChat\Config $config */
$config = require dirname(__DIR__) . '/bootstrap/app.php';
\ChitChat\Theme\Storage\ThemeAssetResponse::respond($config, 'license');
