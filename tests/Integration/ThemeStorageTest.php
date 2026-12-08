<?php

declare(strict_types=1);

namespace ChitChat\Tests\Integration;

use ChitChat\Auth\AuthService;
use ChitChat\Auth\AuthenticatedUser;
use ChitChat\Http\ApiException;
use ChitChat\Tests\Support\HarbourTheme;
use ChitChat\Tests\Support\TemporaryPaths;
use ChitChat\Theme\Package\ThemePackageLimits;
use ChitChat\Theme\Package\ThemePackageRefused;
use ChitChat\Theme\Package\ThemePackageValidator;
use ChitChat\Theme\Storage\StoredFile;
use ChitChat\Theme\Storage\StoredPackage;
use ChitChat\Theme\Storage\ThemeManifest;
use ChitChat\Theme\Storage\ThemeRepository;
use ChitChat\Theme\Storage\ThemeService;
use ChitChat\Theme\ThemePresentation;
use ChitChat\Upload\IncomingFile;
use PDOException;
use RuntimeException;

/** Storing, replacing, removing and downloading the installation theme (#462 PR 4). */
final class ThemeStorageTest extends DatabaseTestCase
{
    use TemporaryPaths;

    private AuthenticatedUser $root;

    protected function setUp(): void
    {
        parent::setUp();
        if (!ThemePackageValidator::available()) {
            self::markTestSkipped('Theme packages need the zip and intl extensions and GD with PNG and WebP.');
        }
        $this->root = (new AuthService($this->pdo, $this->config))->register('Root', 'a very secure password', '127.0.0.1');
    }

    protected function tearDown(): void
    {
        $this->removeTemporaryPaths();
        parent::tearDown();
    }

    public function testAnUploadStoresTheThemeAndPagesReadIt(): void
    {
        self::assertNull(ThemePresentation::current($this->config), 'No theme before an upload.');

        $result = $this->service()->upload($this->root, $this->file(HarbourTheme::zip()), '127.0.0.1');

        self::assertTrue($result['changed']);
        $summary = $result['installation_theme'];
        self::assertIsArray($summary);
        self::assertSame('Harbour', $summary['name']);
        self::assertSame(['dark'], $summary['modes']);
        self::assertSame(['id' => $this->root->id, 'username' => 'Root'], $summary['uploaded_by']);
        self::assertSame(['role' => 'ground', 'value' => '#0b0d10'], $summary['swatches'][0]);
        self::assertSame(['display' => 1, 'body' => 2, 'machine' => 3], $summary['font_roles']);
        self::assertSame(['alt' => 'Harbour Collective', 'mark_url' => '/installation-theme-mark.php?revision=' . $summary['revision']], $summary['header']);
        $revision = $summary['revision'];
        self::assertSame(['number' => 3, 'family' => 'Harbour Mono', 'license_url' => '/installation-theme-license.php?revision=' . $revision . '&license=3'], $summary['fonts'][2]);
        self::assertSame($revision, $this->setting());
        self::assertSame(1, $this->rows('installation_themes'));
        self::assertSame(7, $this->rows('installation_theme_files'));

        $presentation = ThemePresentation::current($this->config);
        self::assertNotNull($presentation);
        self::assertSame($revision, $presentation->revision);
        self::assertSame(['dark'], $presentation->modes);
        self::assertSame('/installation-theme-mark.php?revision=' . $revision, $presentation->header?->mark);

        $audit = $this->audit('installation_theme.uploaded');
        self::assertCount(1, $audit);
        // jsonb keeps no key order.
        self::assertEquals(['name' => 'Harbour', 'version' => '2026.12.1', 'revision' => $revision, 'previous_revision' => null, 'unchanged' => false], $audit[0]);
    }

    public function testTheSamePackageAgainChangesOnlyWhoUploadedItAndWhen(): void
    {
        $service = $this->service();
        $first = $service->upload($this->root, $this->file(HarbourTheme::zip()), '127.0.0.1');
        $this->pdo->exec("UPDATE installation_themes SET uploaded_at = '2000-01-01T00:00:00Z'");
        $other = (new AuthService($this->pdo, $this->config))->register('Second', 'another secure password', '127.0.0.2');
        $this->pdo->exec("INSERT INTO user_roles (user_id, role) VALUES ({$other->id}, 'super_admin')");
        $other = $this->reload($other);

        $again = $service->upload($other, $this->file(HarbourTheme::zip()), '127.0.0.1');

        self::assertFalse($again['changed']);
        self::assertSame($first['installation_theme']['revision'] ?? null, $again['installation_theme']['revision'] ?? null);
        self::assertSame(['id' => $other->id, 'username' => 'Second'], $again['installation_theme']['uploaded_by'] ?? null);
        self::assertStringStartsNotWith('2000-', (string) ($again['installation_theme']['uploaded_at'] ?? ''));
        self::assertSame(1, $this->rows('installation_themes'));
        self::assertSame(7, $this->rows('installation_theme_files'));
        self::assertTrue($this->audit('installation_theme.uploaded')[1]['unchanged']);
    }

    public function testTheSamePackageAfterARemovalIsStoredAgain(): void
    {
        $service = $this->service();
        $first = $service->upload($this->root, $this->file(HarbourTheme::zip()), '127.0.0.1');
        $service->remove($this->root, '127.0.0.1');
        self::assertNull(ThemePresentation::current($this->config));

        $again = $service->upload($this->root, $this->file(HarbourTheme::zip()), '127.0.0.1');

        self::assertTrue($again['changed']);
        self::assertSame($first['installation_theme']['revision'] ?? null, $again['installation_theme']['revision'] ?? null);
        self::assertSame(1, $this->rows('installation_themes'));
    }

    public function testReplacingDeletesTheOldThemeAndItsFiles(): void
    {
        $service = $this->service();
        $old = (string) ($service->upload($this->root, $this->file(HarbourTheme::zip()), '127.0.0.1')['installation_theme']['revision'] ?? '');
        $manifest = HarbourTheme::manifest();
        $manifest['version'] = '2026.12.2';

        $new = (string) ($service->upload($this->root, $this->file(HarbourTheme::zip($manifest)), '127.0.0.1')['installation_theme']['revision'] ?? '');

        self::assertNotSame($old, $new);
        self::assertSame($new, $this->setting());
        self::assertSame(1, $this->rows('installation_themes'));
        self::assertSame(0, (int) $this->pdo->query("SELECT count(*) FROM installation_theme_files WHERE revision = '{$old}'")->fetchColumn());
        $repository = new ThemeRepository($this->pdo);
        self::assertNull($repository->file($old, 'font', 1), 'A stale revision is never served.');
        self::assertNull($repository->mark($old));
        self::assertNotNull($repository->file($new, 'font', 1));
        self::assertSame($old, $this->audit('installation_theme.uploaded')[1]['previous_revision']);
    }

    public function testRemovingReturnsToLanternAndIsAudited(): void
    {
        $service = $this->service();
        $revision = (string) ($service->upload($this->root, $this->file(HarbourTheme::zip()), '127.0.0.1')['installation_theme']['revision'] ?? '');

        $service->remove($this->root, '127.0.0.1');
        $service->remove($this->root, '127.0.0.1');

        self::assertNull($this->setting());
        self::assertSame(0, $this->rows('installation_themes'));
        self::assertSame(0, $this->rows('installation_theme_files'));
        self::assertNull($service->get($this->root)['installation_theme']);
        self::assertSame([['revision' => $revision]], $this->audit('installation_theme.removed'), 'Removing nothing writes no audit.');
    }

    public function testARefusedPackageStoresNothing(): void
    {
        $manifest = HarbourTheme::manifest();
        $manifest['colors']['dark']['text'] = '#1c2027';

        try {
            $this->service()->upload($this->root, $this->file(HarbourTheme::zip($manifest)), '127.0.0.1');
            self::fail('A package below the contrast floor must be refused.');
        } catch (ThemePackageRefused $refused) {
            self::assertNotEmpty($refused->problems);
        }
        self::assertNull($this->setting());
        self::assertSame(0, $this->rows('installation_themes'));
        self::assertSame([], $this->audit('installation_theme.uploaded'));
    }

    public function testOnlyASuperAdministratorMayUseTheTheme(): void
    {
        $member = (new AuthService($this->pdo, $this->config))->register('Member', 'another secure password', '127.0.0.2');
        $service = $this->service();
        $attempts = [
            'get' => static fn () => $service->get($member),
            'upload' => fn () => $service->upload($member, $this->file(HarbourTheme::zip()), '127.0.0.2'),
            'remove' => static fn () => $service->remove($member, '127.0.0.2'),
            'download' => static fn () => $service->download($member),
        ];
        foreach ($attempts as $name => $attempt) {
            try {
                $attempt();
                self::fail("{$name} must need Super-Administrator access.");
            } catch (ApiException $exception) {
                self::assertSame(403, $exception->status, $name);
            }
        }
        self::assertSame(0, $this->rows('installation_themes'));
    }

    public function testTheDownloadIsTheLiveThemeAndValidatesAgain(): void
    {
        $service = $this->service();
        try {
            $service->download($this->root);
            self::fail('There is nothing to download without a theme.');
        } catch (ApiException $exception) {
            self::assertSame(404, $exception->status);
        }
        $manifest = HarbourTheme::manifest();
        $manifest['header']['mark'] = 'images/harbour-mark.webp';
        $files = HarbourTheme::files();
        unset($files['images/harbour-mark.png']);
        $files['images/harbour-mark.webp'] = HarbourTheme::mark(format: 'webp');
        $revision = $service->upload($this->root, $this->file(HarbourTheme::zip($manifest, $files)), '127.0.0.1')['installation_theme']['revision'] ?? null;

        $download = $service->download($this->root);
        $again = $service->download($this->root);

        self::assertMatchesRegularExpression('/^installation-theme-[0-9a-f]{12}\.zip\z/', $download['name']);
        self::assertSame($download['bytes'], $again['bytes'], 'The same theme downloads as the same bytes.');
        $package = ThemePackageValidator::validate($download['bytes']);
        self::assertSame('Harbour', $package->name);
        self::assertSame('images/mark.png', $package->header?->mark, 'The mark comes back as the re-encoded PNG, under the fixed name.');
        self::assertSame($revision, ThemeManifest::fromPackage($package)->revision);
    }

    public function testALicenceAndAFontFileSharedByTwoFontsAreStoredOnce(): void
    {
        // One OFL for two fonts, and a font file both use (#478 review): this was a 500.
        $manifest = HarbourTheme::manifest();
        $manifest['fonts'][1]['license'] = $manifest['fonts'][0]['license'];
        $manifest['fonts'][1]['files'][] = ['file' => 'fonts/harbour-sans-700.woff2', 'weight' => 800];
        $files = HarbourTheme::files();
        unset($files['fonts/ofl-harbour-text.txt']);
        $service = $this->service();

        $summary = $service->upload($this->root, $this->file(HarbourTheme::zip($manifest, $files)), '127.0.0.1')['installation_theme'];

        self::assertIsArray($summary);
        $revision = $summary['revision'];
        self::assertSame(4, (int) $this->pdo->query("SELECT count(*) FROM installation_theme_files WHERE kind = 'font'")->fetchColumn());
        self::assertSame(2, (int) $this->pdo->query("SELECT count(*) FROM installation_theme_files WHERE kind = 'license'")->fetchColumn());
        self::assertSame(['/installation-theme-license.php?revision=' . $revision . '&license=1', '/installation-theme-license.php?revision=' . $revision . '&license=1',
            '/installation-theme-license.php?revision=' . $revision . '&license=2'], array_column($summary['fonts'], 'license_url'));
        $repository = new ThemeRepository($this->pdo);
        self::assertSame($files['licenses/ofl-harbour-mono.txt'], $repository->file($revision, 'license', 2));
        self::assertNull($repository->file($revision, 'license', 3));
        self::assertSame($files['fonts/harbour-sans-700.woff2'], $repository->file($revision, 'font', 2));
        self::assertNull($repository->file($revision, 'font', 5));
        $package = ThemePackageValidator::validate($service->download($this->root)['bytes']);
        self::assertSame($revision, ThemeManifest::fromPackage($package)->revision, 'The download is the same theme.');
    }

    public function testAThemeStoredWithItsOwnMarkNameDownloadsUnderTheFixedName(): void
    {
        // Themes stored by v3.21.0 kept the package's mark name (images/{name}.png). They still
        // read, and the download never takes that name from the row (#478 re-check).
        $service = $this->service();
        $revision = $service->upload($this->root, $this->file(HarbourTheme::zip()), '127.0.0.1')['installation_theme']['revision'] ?? null;
        $this->pdo->exec("UPDATE installation_themes SET manifest = jsonb_set(manifest, '{header,mark}', '\"images/harbour-mark.png\"')");
        ThemePresentation::forgetCurrent();
        self::assertNotNull(ThemePresentation::current($this->config)?->header, 'It still reads.');

        $download = $service->download($this->root)['bytes'];

        $zip = new \ZipArchive();
        $path = $this->temporaryFile($download);
        self::assertTrue($zip->open($path));
        $names = [];
        for ($index = 0; $index < $zip->numFiles; ++$index) {
            $names[] = (string) $zip->getNameIndex($index);
        }
        $zip->close();
        self::assertContains('images/mark.png', $names);
        self::assertNotContains('images/harbour-mark.png', $names);
        $package = ThemePackageValidator::validate($download);
        self::assertSame('images/mark.png', $package->header?->mark);
        self::assertSame($revision, ThemeManifest::fromPackage($package)->revision, 'It uploads as the theme a fresh upload stores.');
    }

    public function testTheSettingsSayWhetherUploadIsAvailable(): void
    {
        $policy = $this->service()->get($this->root)['upload_policy'];

        self::assertTrue($policy['enabled']);
        self::assertNull($policy['reason']);
        self::assertSame(ThemeService::limits()->maxBytes, $policy['max_bytes']);
        self::assertLessThanOrEqual(ThemePackageLimits::ARCHIVE_BYTES, $policy['max_bytes']);
    }

    public function testTheTotalSizeIsHeldInsideTheTransaction(): void
    {
        $manifest = HarbourTheme::manifest();
        $files = [];
        for ($ordinal = 1; $ordinal <= 6; ++$ordinal) {
            $files[] = new StoredFile('font', $ordinal, "fonts/f{$ordinal}.woff2", str_repeat('x', ThemePackageLimits::FONT_FILE_BYTES));
        }
        for ($ordinal = 1; $ordinal <= 3; ++$ordinal) {
            $files[] = new StoredFile('license', $ordinal, "licenses/l{$ordinal}.txt", str_repeat('l', ThemePackageLimits::LICENSE_BYTES));
        }
        $package = new StoredPackage($manifest, $files, str_repeat('m', ThemePackageLimits::MARK_BYTES));
        $repository = new ThemeRepository($this->pdo);

        // Every row is within its own cap; only the database's total in the transaction catches it,
        // as a refusal the upload answers with 422.
        $this->pdo->beginTransaction();
        try {
            $repository->activate($package, $repository->lockSettings(), $this->root->id);
            self::fail('A theme over the uncompressed cap must not be stored.');
        } catch (ThemePackageRefused $refused) {
            self::assertSame('theme package: is larger than 8 MB once stored (theme.json, the mark as PNG and every font and licence count)', (string) $refused->problems[0]);
        } finally {
            $this->pdo->rollBack();
        }
        self::assertSame(0, $this->rows('installation_themes'));
    }

    public function testEachStoredFileIsHeldToItsOwnCap(): void
    {
        $this->pdo->exec("INSERT INTO installation_themes (revision, manifest) VALUES ('" . str_repeat('a', 64) . "', '{}')");
        $this->expectException(PDOException::class);
        $statement = $this->pdo->prepare("INSERT INTO installation_theme_files (revision, ordinal, kind, path, bytes) VALUES (:revision, 1, 'font', 'fonts/a.woff2', :bytes)");
        $statement->bindValue(':revision', str_repeat('a', 64));
        $statement->bindValue(':bytes', str_repeat('x', ThemePackageLimits::FONT_FILE_BYTES + 1), \PDO::PARAM_LOB);
        $statement->execute();
    }

    public function testADamagedStoredThemeShowsLanternAndIsLoggedOnceWithoutItsContent(): void
    {
        $this->service()->upload($this->root, $this->file(HarbourTheme::zip()), '127.0.0.1');
        $this->pdo->exec("UPDATE installation_themes SET manifest = jsonb_set(manifest, '{colors,dark,text}', '\"#d8dde5; } body { display: none\"')");
        ThemePresentation::forgetCurrent();
        $log = $this->temporaryFile();
        $previous = ini_set('error_log', $log);
        try {
            self::assertNull(ThemePresentation::current($this->config));
            self::assertNull(ThemePresentation::current($this->config));
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
        }
        $logged = (string) file_get_contents($log);
        self::assertSame(1, substr_count($logged, 'The installation theme could not be read (UnexpectedValueException)'));
        self::assertStringNotContainsString('display: none', $logged);
        self::assertStringNotContainsString('Harbour', $logged);
    }

    public function testTheCardIsToldWhenTheStoredThemeCantBeReadAndCanStillRemoveIt(): void
    {
        // A stored theme that fails its read-back check on this server (an older PCRE, a damaged
        // row): get.php reports it instead of a 500, with the pages' log line and nothing from
        // the theme, and removal still works because it never reads the theme.
        $service = $this->service();
        $service->upload($this->root, $this->file(HarbourTheme::zip()), '127.0.0.1');
        self::assertArrayNotHasKey('stored_theme_unreadable', $service->get($this->root), 'Only there when it applies.');
        $this->pdo->exec("UPDATE installation_themes SET manifest = jsonb_set(manifest, '{colors,dark,text}', '\"#d8dde5; } body { display: none\"')");
        ThemePresentation::forgetCurrent();
        $log = $this->temporaryFile();
        $previous = ini_set('error_log', $log);
        try {
            $settings = $service->get($this->root);
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
        }

        self::assertNull($settings['installation_theme']);
        self::assertTrue($settings['stored_theme_unreadable'] ?? null);
        self::assertTrue($settings['upload_policy']['enabled']);
        $logged = (string) file_get_contents($log);
        self::assertSame(1, substr_count($logged, 'The installation theme could not be read (UnexpectedValueException); pages show the built-in look.'));
        self::assertStringNotContainsString('display: none', $logged);
        self::assertStringNotContainsString('Harbour', $logged);

        $service->remove($this->root, '127.0.0.1');
        $after = $service->get($this->root);
        self::assertNull($after['installation_theme']);
        self::assertArrayNotHasKey('stored_theme_unreadable', $after);
        self::assertSame(0, $this->rows('installation_themes'));
    }

    public function testUploadingTheSameThemeAgainRepairsADamagedStoredCopy(): void
    {
        // "Upload it again", as the card suggests: the same package is stored afresh, so the
        // damage goes, though the answer still says nothing changed.
        $service = $this->service();
        $revision = $service->upload($this->root, $this->file(HarbourTheme::zip()), '127.0.0.1')['installation_theme']['revision'] ?? null;
        $this->pdo->exec("UPDATE installation_themes SET manifest = jsonb_set(manifest, '{colors,dark,text}', '\"#d8dde5; } body { display: none\"')");
        ThemePresentation::forgetCurrent();

        $again = $service->upload($this->root, $this->file(HarbourTheme::zip()), '127.0.0.1');

        self::assertFalse($again['changed']);
        self::assertSame($revision, $again['installation_theme']['revision'] ?? null);
        self::assertArrayNotHasKey('stored_theme_unreadable', $service->get($this->root));
        ThemePresentation::forgetCurrent();
        self::assertSame($revision, ThemePresentation::current($this->config)?->revision, 'Pages wear it again.');
        self::assertSame(1, $this->rows('installation_themes'));
        self::assertSame(7, $this->rows('installation_theme_files'), 'Stored afresh, with no stray rows.');
        self::assertSame(['id' => $this->root->id, 'username' => 'Root'], $again['installation_theme']['uploaded_by'] ?? null);
    }

    public function testADatabaseOutageShowsLantern(): void
    {
        $saved = getenv('DB_HOST');
        putenv('DB_HOST=' . $this->temporaryDirectory() . '/no-database');
        $log = $this->temporaryFile();
        $previous = ini_set('error_log', $log);
        try {
            $config = \ChitChat\Config::fromEnvironment();
            ThemePresentation::forgetCurrent();
            self::assertNull(ThemePresentation::current($config));
        } finally {
            putenv($saved === false ? 'DB_HOST' : 'DB_HOST=' . $saved);
            ini_set('error_log', $previous === false ? '' : $previous);
            ThemePresentation::forgetCurrent();
        }
        self::assertStringContainsString('The installation theme could not be read', (string) file_get_contents($log));
    }

    private function service(): ThemeService
    {
        return new ThemeService($this->pdo, $this->config);
    }

    /** @return \Closure(): IncomingFile */
    private function file(string $zip): \Closure
    {
        $path = $this->temporaryFile($zip);

        return static fn (): IncomingFile => IncomingFile::forTesting('harbour.zip', $path);
    }

    private function setting(): ?string
    {
        $value = $this->pdo->query('SELECT installation_theme_revision FROM system_settings WHERE id = 1')->fetchColumn();

        return is_string($value) ? $value : null;
    }

    private function rows(string $table): int
    {
        return (int) $this->pdo->query("SELECT count(*) FROM {$table}")->fetchColumn();
    }

    /** @return list<array<string, mixed>> */
    private function audit(string $action): array
    {
        $statement = $this->pdo->prepare('SELECT metadata_json::text FROM audit_log WHERE action = :action ORDER BY id');
        $statement->execute(['action' => $action]);

        return array_map(static fn (string $json): array => (array) json_decode($json, true), $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function reload(AuthenticatedUser $user): AuthenticatedUser
    {
        return (new \ChitChat\Auth\UserRepository($this->pdo))->findAuthenticatedById($user->id) ?? throw new RuntimeException('User missing.');
    }
}
