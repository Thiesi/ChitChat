<?php

declare(strict_types=1);

// Test-only (#429): prints, as JSON, the parts of the sign-in page that come from settings,
// exactly as the server renders them: the description (from "text", "lang", "app") and the
// lockup (from "lockup": {"name", "platform_line", "heading_id", "horizontal"}). The mocked
// presentation specs place them in the real page without a database. Never served by public/.
require dirname(__DIR__, 3) . '/vendor/autoload.php';

$input = json_decode((string) stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
if (!is_array($input) || !is_string($input['text'] ?? null) || !is_string($input['lang'] ?? null) || !is_string($input['app'] ?? null)) {
    throw new InvalidArgumentException('Expected {"text": "...", "lang": "de|en", "app": "...", "lockup": {...}?}.');
}
$text = \ChitChat\Admin\SignInDescriptionService::normalize($input['text']);
$lockup = is_array($input['lockup'] ?? null) ? $input['lockup'] : null;
echo json_encode([
    'description' => \ChitChat\View\SignInDescription::html(
        $text === null ? null : ['text' => $text, 'lang' => \ChitChat\Admin\SignInDescriptionService::language($input['lang'])],
        htmlspecialchars($input['app'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
    ),
    'lockup' => $lockup === null ? null : \ChitChat\View\Lockup::render(
        (string) $lockup['name'],
        '/assets/app-icons/icon-192.png',
        (string) ($lockup['heading_id'] ?? 'auth-title'),
        (bool) ($lockup['horizontal'] ?? false),
        (bool) $lockup['platform_line'],
    ),
], JSON_THROW_ON_ERROR);
