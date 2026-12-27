<?php

declare(strict_types=1);

namespace ChitChat\Tests\Support;

use ZipArchive;

/**
 * The fictional Harbour theme from the #462 spec, as a package: the manifest, its files and the
 * ZIP. Tests and fixtures use only this; no real brand's theme goes into the repository.
 */
final class HarbourTheme
{
    public const DARK = [
        'ground' => '#0b0d10', 'surface' => '#14171c', 'raised' => '#1c2027', 'line' => '#2a2f38',
        'field-line' => '#6f7785', 'text' => '#d8dde5', 'text-muted' => '#99a2b0',
        'signature' => '#8fb3d9', 'on-signature' => '#0a0f16', 'signature-text' => '#8fb3d9', 'signature-hover' => '#adc7e4',
        'outgoing' => '#1c2836', 'on-outgoing' => '#d8dde5',
        'presence' => '#4cc38a', 'presence-text' => '#8fb3d9', 'presence-wash' => '#1b2532',
        'live' => '#4cc38a', 'mention' => '#8fb3d9', 'mention-text' => '#8fb3d9', 'mention-wash' => '#1b2532',
        'unsure-line' => '#e3b341', 'warning' => '#e3b341', 'error' => '#e3b341', 'steward' => '#d8dde5',
        'accent-stripe' => '#2f81f7',
    ];

    /**
     * A frame for Harbour's bar (`header.frame`), for the tests that give it one: harbour.example's
     * own header is 1120 px wide. The manifest below has none, so the bar keeps ChitChat's layout.
     */
    public const FRAME = ['width' => 1120, 'padding' => 24, 'top' => 12, 'narrow' => ['max_width' => 600, 'mark_height' => 40]];

    private function __construct()
    {
    }

    /** @return array<string, mixed> */
    public static function manifest(): array
    {
        return [
            'format' => 1,
            'name' => 'Harbour',
            'version' => '2026.12.1',
            'about' => "Harbour Collective's look, from harbour.example's stylesheet at 4f2c9e1.",
            'modes' => ['dark'],
            'colors' => ['dark' => self::DARK],
            'type' => [
                'body' => ['font' => 'body', 'weight' => 300],
                'display' => ['font' => 'display', 'weight' => 700, 'case' => 'uppercase', 'tracking' => 0.04],
                'control' => ['font' => 'display', 'weight' => 600, 'case' => 'uppercase', 'tracking' => 0.06],
                'machine' => ['font' => 'mono', 'tracking' => 0.04],
            ],
            'fonts' => [
                ['id' => 'display', 'family' => 'Harbour Sans', 'fallback' => 'sans-serif',
                    'files' => [['file' => 'fonts/harbour-sans-600.woff2', 'weight' => 600], ['file' => 'fonts/harbour-sans-700.woff2', 'weight' => 700]],
                    'license' => 'fonts/ofl-harbour-sans.txt'],
                ['id' => 'body', 'family' => 'Harbour Text', 'fallback' => 'sans-serif',
                    'files' => [['file' => 'fonts/harbour-text-variable.woff2', 'weight' => [100, 900]]],
                    'license' => 'fonts/ofl-harbour-text.txt'],
                ['id' => 'mono', 'family' => 'Harbour Mono', 'fallback' => 'monospace',
                    'files' => [['file' => 'fonts/harbour-mono-400.woff2', 'weight' => 400]],
                    'license' => 'licenses/ofl-harbour-mono.txt'],
            ],
            'shape' => ['radius-1' => 0, 'radius-2' => 0, 'radius-field' => 0, 'radius-bubble' => 0.125, 'radius-sheet' => 0, 'radius-pill' => 'pill'],
            'switches' => ['presence_style' => 'lamp', 'warm_glow' => false, 'sign_in_illustration' => false, 'panel_shadows' => false],
            'header' => [
                'mark' => 'images/harbour-mark.png', 'alt' => 'Harbour Collective', 'href' => 'https://harbour.example/',
                'link' => ['label' => 'Programme', 'href' => 'https://harbour.example/programme/'],
            ],
            'footer' => [
                'lead' => 'Part of', 'parent' => ['label' => 'Harbour Collective', 'href' => 'https://harbour.example/'],
                'note' => 'Pier 2 · Blue quay',
                'links' => [
                    ['label' => 'Impressum', 'href' => 'https://harbour.example/impressum/', 'lang' => 'de'],
                    ['label' => 'Datenschutz', 'href' => 'https://harbour.example/datenschutz/#chat', 'lang' => 'de'],
                ],
            ],
            'sign_in' => ['eyebrow' => 'Pier 2 · Blue quay · Chat'],
        ];
    }

    /** @return array<string, string> The files the Harbour manifest names. */
    public static function files(): array
    {
        $licence = "Fictional licence for the Harbour test fonts.\n";

        return [
            'fonts/harbour-sans-600.woff2' => self::woff2(),
            'fonts/harbour-sans-700.woff2' => self::woff2(1),
            'fonts/harbour-text-variable.woff2' => self::woff2(2),
            'fonts/harbour-mono-400.woff2' => self::woff2(3),
            'fonts/ofl-harbour-sans.txt' => $licence,
            'fonts/ofl-harbour-text.txt' => $licence,
            'licenses/ofl-harbour-mono.txt' => $licence,
            'images/harbour-mark.png' => self::mark(),
        ];
    }

    /**
     * @param array<string, mixed>|null $manifest null for no theme.json; the Harbour manifest by default
     * @param array<string, string>|null $files
     */
    public static function zip(?array $manifest = [], ?array $files = null): string
    {
        $manifest = $manifest === [] ? self::manifest() : $manifest;
        $path = TestScratch::path('harbour-theme') . '.zip';
        $archive = new ZipArchive();
        $archive->open($path, ZipArchive::CREATE | ZipArchive::EXCL);
        if ($manifest !== null) {
            $archive->addFromString('theme.json', (string) json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        }
        foreach ($files ?? self::files() as $name => $bytes) {
            $archive->addFromString($name, $bytes);
        }
        $archive->close();
        $zip = (string) file_get_contents($path);
        TestScratch::remove($path);

        return $zip;
    }

    /** The smallest well-formed WOFF2: the header, one untransformed table, four bytes of data ($salt tells files apart). */
    public static function woff2(int $salt = 0): string
    {
        $directory = "\x01" . "\x36";
        $data = pack('N', $salt);
        $length = 48 + strlen($directory) + strlen($data);

        return 'wOF2' . "\x00\x01\x00\x00" . pack('NnnNNnnNNNNN', $length, 1, 0, 54, strlen($data), 1, 0, 0, 0, 0, 0, 0)
            . $directory . $data;
    }

    public static function mark(int $width = 300, int $height = 100, string $format = 'png'): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 0x2f, 0x81, 0xf7));
        ob_start();
        $format === 'webp' ? imagewebp($image) : imagepng($image);

        return (string) ob_get_clean();
    }
}
