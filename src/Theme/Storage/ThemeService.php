<?php

declare(strict_types=1);
namespace ChitChat\Theme\Storage;

use ChitChat\Audit\AuditLogger;
use ChitChat\Auth\AuthenticatedUser;
use ChitChat\Config;
use ChitChat\Http\ApiException;
use ChitChat\Http\RateLimiter;
use ChitChat\Theme\Package\ThemePackageLimits;
use ChitChat\Theme\Package\ThemePackageValidator;
use ChitChat\Theme\ThemeAssets;
use ChitChat\Theme\ThemePresentation;
use ChitChat\Upload\AttachmentUploadLimits;
use ChitChat\Upload\IncomingFile;
use PDO;
use RuntimeException;
use Throwable;
use UnexpectedValueException;
use ZipArchive;

/**
 * Upload, removal, the admin summary and the admin download of the installation theme
 * (#462 PR 4). Super-Administrator only. The endpoints add CSRF and the privileged step-up for
 * upload and removal, as for the installation icon.
 *
 * A refused package throws ThemePackageRefused, which the upload endpoint answers as a 422
 * with every problem as JSON data. Nothing here returns HTML: the admin card shows problem
 * keys and messages as text.
 */
final readonly class ThemeService
{
    private ThemeRepository $repository;

    public function __construct(private PDO $pdo, private Config $config)
    {
        $this->repository = new ThemeRepository($pdo);
    }

    public static function requireAdministrator(AuthenticatedUser $actor): void
    {
        if (!$actor->hasRole('super_admin')) {
            throw new ApiException(403, 'forbidden', 'The installation theme requires Super-Administrator access.');
        }
    }

    public static function limits(): AttachmentUploadLimits
    {
        return AttachmentUploadLimits::fromIni(ThemePackageLimits::ARCHIVE_BYTES,
            ini_get('upload_max_filesize') ?: '0', ini_get('post_max_size') ?: '0');
    }

    /**
     * The active theme for the admin card. A stored theme that fails its read-back check on this
     * server (StoredTheme, for example under an older PCRE) is reported as unreadable rather than
     * a 500, so the card can still offer removal and upload; pages show Lantern meanwhile. Only
     * that failure: a database error or a missing row stays an error.
     *
     * @return array{installation_theme: array<string, mixed>|null, stored_theme_unreadable?: true, upload_policy: array{enabled: bool, reason: ?string, max_bytes: int}}
     */
    public function get(AuthenticatedUser $actor): array
    {
        self::requireAdministrator($actor);
        $policy = self::uploadPolicy(ThemePackageValidator::available(), self::limits()->maxBytes);
        try {
            return ['installation_theme' => $this->describe(), 'upload_policy' => $policy];
        } catch (UnexpectedValueException $exception) {
            ThemePresentation::logUnreadable($exception);

            return ['installation_theme' => null, 'stored_theme_unreadable' => true, 'upload_policy' => $policy];
        }
    }

    /**
     * Whether this server can take a theme upload, and if not why: 'extensions' when zip, intl
     * or GD with WebP is missing, 'upload_limit' when PHP's upload limits leave no room.
     *
     * @return array{enabled: bool, reason: ?string, max_bytes: int}
     */
    public static function uploadPolicy(bool $available, int $maxBytes): array
    {
        $reason = !$available ? 'extensions' : ($maxBytes <= 0 ? 'upload_limit' : null);

        return ['enabled' => $reason === null, 'reason' => $reason, 'max_bytes' => max(0, $maxBytes)];
    }

    /**
     * Validates and stores a package as the active theme.
     *
     * @param \Closure(): IncomingFile $file read only after the role, rate and size checks
     * @return array{installation_theme: array<string, mixed>|null, changed: bool}
     */
    public function upload(AuthenticatedUser $actor, \Closure $file, string $ip): array
    {
        self::requireAdministrator($actor);
        if (!ThemePackageValidator::available()) {
            throw new ApiException(503, 'theme_upload_unavailable', 'Theme upload is unavailable: the server needs the zip, intl and GD (with WebP) PHP extensions.');
        }
        (new RateLimiter($this->pdo, $this->config->rateLimits))->consume('installation_theme_update', 'user:' . $actor->id);
        $limits = self::limits();
        $limits->requireBodyFits($_SERVER['CONTENT_LENGTH'] ?? null);
        $bytes = self::read($file());
        $package = ThemeManifest::fromPackage(ThemePackageValidator::validate($bytes));

        $this->pdo->beginTransaction();
        try {
            $previous = $this->repository->lockSettings();
            $changed = $this->repository->activate($package, $previous, $actor->id);
            (new AuditLogger($this->pdo))->log(actorUserId: $actor->id, action: 'installation_theme.uploaded',
                subjectType: 'system_settings', subjectId: '1',
                metadata: ['name' => $package->manifest['name'], 'version' => $package->manifest['version'],
                    'revision' => $package->revision, 'previous_revision' => $previous, 'unchanged' => !$changed],
                ipAddress: $ip);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
        ThemePresentation::forgetCurrent();

        return ['installation_theme' => $this->describe(), 'changed' => $changed];
    }

    /** Removes the active theme; pages return to Lantern. Removing when there is none changes nothing. */
    public function remove(AuthenticatedUser $actor, string $ip): void
    {
        self::requireAdministrator($actor);
        (new RateLimiter($this->pdo, $this->config->rateLimits))->consume('installation_theme_update', 'user:' . $actor->id);
        $this->pdo->beginTransaction();
        try {
            $previous = $this->repository->lockSettings();
            if ($previous !== null) {
                $this->repository->remove($previous, $actor->id);
                (new AuditLogger($this->pdo))->log(actorUserId: $actor->id, action: 'installation_theme.removed',
                    subjectType: 'system_settings', subjectId: '1', metadata: ['revision' => $previous], ipAddress: $ip);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
        ThemePresentation::forgetCurrent();
    }

    /**
     * The active theme rebuilt as a package: the stored manifest as theme.json, the fonts and
     * licences at their package paths, and the re-encoded mark. Downloading gives what is
     * live, and it validates again.
     *
     * @return array{name: string, bytes: string}
     */
    public function download(AuthenticatedUser $actor): array
    {
        self::requireAdministrator($actor);
        $stored = $this->repository->activePackage();
        if ($stored === null) {
            throw new ApiException(404, 'installation_theme_missing', 'There is no installation theme to download.');
        }
        if (!class_exists(ZipArchive::class)) {
            throw new ApiException(503, 'theme_download_unavailable', 'Theme download is unavailable: the server needs the zip PHP extension.');
        }
        $manifest = $stored['manifest'];
        // The mark always under the fixed name ThemeManifest stores, never a name read back from
        // the row. A theme stored before that name was fixed downloads with it too, so it uploads
        // again as a new revision with the same look.
        $mark = null;
        if (is_array($manifest['header'] ?? null) && $stored['mark'] !== null) {
            $manifest['header']['mark'] = ThemeManifest::MARK_PATH;
            $mark = $stored['mark'];
        }
        $entries = ['theme.json' => StoredPackage::json($manifest, pretty: true) . "\n"];
        foreach ($stored['files'] as $file) {
            $entries[$file->path] = $file->bytes;
        }
        if ($mark !== null) {
            $entries[ThemeManifest::MARK_PATH] = $mark;
        }
        $name = 'installation-theme-' . substr(hash('sha256', StoredPackage::json($manifest)), 0, 12) . '.zip';

        return ['name' => $name, 'bytes' => self::zip($entries)];
    }

    /** @return array<string, mixed>|null */
    private function describe(): ?array
    {
        $active = $this->repository->activeWithAttribution();
        if ($active === null) {
            return null;
        }
        $theme = $active['theme'];
        $swatchMode = in_array('dark', $theme->modes, true) ? 'dark' : 'light';
        $swatches = [];
        foreach (['ground', 'surface', 'text', 'signature', 'live', 'mention'] as $role) {
            $swatches[] = ['role' => $role, 'value' => $theme->colors[$swatchMode][$role]];
        }
        $fonts = [];
        foreach ($theme->fonts as $index => $font) {
            $fonts[] = ['number' => $index + 1, 'family' => $font['family'], 'license_url' => ThemeAssets::licenseUrl($theme->revision, $font['license'])];
        }

        return [
            'revision' => $theme->revision,
            'name' => $theme->name,
            'version' => $theme->version,
            'about' => $theme->about,
            'modes' => $theme->modes,
            'uploaded_at' => $active['uploaded_at'],
            'uploaded_by' => $active['uploaded_by'],
            'swatches' => $swatches,
            'swatch_mode' => $swatchMode,
            'fonts' => $fonts,
            'font_roles' => ['display' => $this->fontRole($theme, 'display'), 'body' => $this->fontRole($theme, 'body'), 'machine' => $this->fontRole($theme, 'machine')],
            'header' => $theme->header === null ? null : ['alt' => $theme->header->alt, 'mark_url' => $theme->header->mark],
            'footer' => $theme->footer !== null,
        ];
    }

    /** The font number a type role uses, or null for Lantern's font in that role. */
    private function fontRole(StoredTheme $theme, string $role): ?int
    {
        return $theme->type[$role]['font'] ?? null;
    }

    private static function read(IncomingFile $file): string
    {
        $maxBytes = ThemePackageLimits::ARCHIVE_BYTES;
        // One byte past the cap is enough to know it's too large.
        $bytes = file_get_contents($file->temporaryPath, false, null, 0, ThemePackageLimits::ARCHIVE_BYTES + 1);
        if (!is_string($bytes)) {
            throw new RuntimeException('The uploaded theme package could not be read.');
        }
        if (strlen($bytes) > $maxBytes) {
            throw new ApiException(413, 'theme_package_too_large', 'A theme package may be at most 4 MB.', maxBytes: $maxBytes);
        }

        return $bytes;
    }

    /** @param array<string, string> $entries */
    private static function zip(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'chitchat-theme-');
        if ($path === false) {
            throw new RuntimeException('Unable to build the theme package.');
        }
        try {
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Unable to build the theme package.');
            }
            foreach ($entries as $name => $bytes) {
                $zip->addFromString($name, $bytes);
                // A fixed time: the same theme always downloads as the same bytes.
                $zip->setMtimeName($name, 1_577_836_800);
            }
            if (!$zip->close()) {
                throw new RuntimeException('Unable to build the theme package.');
            }
            $bytes = file_get_contents($path);
            if (!is_string($bytes)) {
                throw new RuntimeException('Unable to build the theme package.');
            }

            return $bytes;
        } finally {
            @unlink($path);
        }
    }
}
