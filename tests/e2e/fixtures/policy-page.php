<?php

declare(strict_types=1);

// Test-only (#429): prints a public document page exactly as PolicyPage renders it,
// from documents given on stdin, so the mocked presentation specs can check the
// server-rendered page (lang on each part, axe) without a database. Never served by public/.
require dirname(__DIR__, 3) . '/vendor/autoload.php';

$input = json_decode((string) stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
if (!is_array($input) || !is_string($input['kind'] ?? null) || !is_array($input['documents'] ?? null)) {
    throw new InvalidArgumentException('Expected {"kind": "...", "documents": {...}}.');
}
// Hosted text goes through the real renderer, as PolicyService::publicDocument() does.
$documents = array_map(static function (?array $document): ?array {
    if ($document === null || ($document['source'] ?? '') !== 'hosted') {
        return $document;
    }
    $document['html'] = (new \ChitChat\Policy\PolicyMarkdownRenderer())->convert((string) $document['markdown']);
    if (is_array($document['translation'] ?? null)) {
        $document['translation']['html'] = (new \ChitChat\Policy\PolicyMarkdownRenderer(1))->convert((string) $document['translation']['markdown']);
    }
    return $document;
}, $input['documents']);
\ChitChat\View\PolicyLinks::useDocuments($documents);
$document = $documents[$input['kind']] ?? null;
if (!is_array($document)) {
    throw new InvalidArgumentException('The requested document is missing from "documents".');
}
echo \ChitChat\View\PolicyPage::render(\ChitChat\Config::fromEnvironment(), $input['kind'], $document);
