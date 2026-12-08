<?php

declare(strict_types=1);
namespace ChitChat\Theme\Storage;

use ChitChat\Theme\Package\ThemePackageLimits;
use ChitChat\Theme\Package\ThemePackageRefused;
use ChitChat\Theme\Package\ThemeProblem;
use JsonException;
use PDO;
use RuntimeException;

/**
 * The stored installation theme (#462 PR 4). At most one exists: system_settings points at it,
 * and replacing or removing it deletes the old row with its files in the same transaction.
 *
 * The writing methods expect the caller's transaction, opened with lockSettings() first, so
 * concurrent uploads and removals are serialised on the settings row.
 */
final readonly class ThemeRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    /** The active theme, or null for Lantern. One query, without the font or mark bytes. */
    public function active(): ?StoredTheme
    {
        $statement = $this->pdo->query(<<<'SQL'
SELECT s.installation_theme_revision AS revision, t.manifest::text AS manifest, t.mark_png IS NOT NULL AS has_mark
FROM system_settings s
LEFT JOIN installation_themes t ON t.revision = s.installation_theme_revision
WHERE s.id = 1
SQL);
        $row = $statement === false ? false : $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new RuntimeException('System settings are missing.');
        }
        if ($row['revision'] === null) {
            return null;
        }
        if (!is_string($row['manifest'])) {
            throw new RuntimeException('The active installation theme is missing.');
        }

        return StoredTheme::read((string) $row['revision'], self::decode($row['manifest']), (bool) $row['has_mark']);
    }

    /**
     * The active theme with who uploaded it and when, for the admin card.
     *
     * @return array{theme: StoredTheme, uploaded_at: string, uploaded_by: array{id: int, username: string}|null}|null
     */
    public function activeWithAttribution(): ?array
    {
        $theme = $this->active();
        if ($theme === null) {
            return null;
        }
        $statement = $this->pdo->prepare(<<<'SQL'
SELECT t.uploaded_at, t.uploaded_by, u.username
FROM installation_themes t LEFT JOIN users u ON u.id = t.uploaded_by
WHERE t.revision = :revision
SQL);
        $statement->execute(['revision' => $theme->revision]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new RuntimeException('The active installation theme is missing.');
        }

        return ['theme' => $theme,
            'uploaded_at' => (new \DateTimeImmutable((string) $row['uploaded_at']))->format(DATE_ATOM),
            'uploaded_by' => $row['uploaded_by'] === null ? null
                : ['id' => (int) $row['uploaded_by'], 'username' => (string) ($row['username'] ?? 'Deleted account')]];
    }

    /** Locks the settings row and answers the active revision. Call inside a transaction. */
    public function lockSettings(): ?string
    {
        $statement = $this->pdo->query('SELECT installation_theme_revision FROM system_settings WHERE id = 1 FOR UPDATE');
        $value = $statement === false ? false : $statement->fetchColumn();

        return is_string($value) ? $value : null;
    }

    /**
     * Stores a package as the active theme and deletes the previous one. Uploading the active
     * package again changes nothing but who uploaded it and when. Call inside a transaction,
     * after lockSettings().
     *
     * @return bool whether the theme changed (false for the same package again)
     * @throws ThemePackageRefused when the theme as stored is larger than a package may be
     */
    public function activate(StoredPackage $package, ?string $previous, int $actorId): bool
    {
        if ($previous === $package->revision) {
            // The same theme again: stored afresh from the validated package, so a stored copy that
            // no longer reads back (a damaged row) is repaired. Still answered as unchanged, with
            // the new uploaded_at and uploaded_by.
            $this->point(null, $actorId);
            $this->delete($previous);
            $this->insert($package, $actorId);
            $this->point($package->revision, $actorId);

            return false;
        }
        $this->insert($package, $actorId);
        $this->point($package->revision, $actorId);
        $this->delete($previous);

        return true;
    }

    /** Stores a package's rows and holds their total to the uncompressed cap. */
    private function insert(StoredPackage $package, int $actorId): void
    {
        $insert = $this->pdo->prepare('INSERT INTO installation_themes (revision, manifest, mark_png, uploaded_by) VALUES (:revision, CAST(:manifest AS jsonb), :mark, :actor)');
        $insert->bindValue(':revision', $package->revision);
        $insert->bindValue(':manifest', StoredPackage::json($package->manifest));
        $insert->bindValue(':mark', $package->markPng, $package->markPng === null ? PDO::PARAM_NULL : PDO::PARAM_LOB);
        $insert->bindValue(':actor', $actorId, PDO::PARAM_INT);
        $insert->execute();
        $file = $this->pdo->prepare(<<<'SQL'
INSERT INTO installation_theme_files (revision, ordinal, kind, path, bytes)
VALUES (:revision, :ordinal, :kind, :path, :bytes)
SQL);
        foreach ($package->files as $stored) {
            $file->bindValue(':revision', $package->revision);
            $file->bindValue(':ordinal', $stored->ordinal, PDO::PARAM_INT);
            $file->bindValue(':kind', $stored->kind);
            $file->bindValue(':path', $stored->path);
            $file->bindValue(':bytes', $stored->bytes, PDO::PARAM_LOB);
            $file->execute();
        }
        // The total across rows, which no CHECK can see: the database's own count, in this
        // transaction. The re-serialised theme.json and the re-encoded mark can make it larger
        // than the uploaded package was.
        $total = $this->pdo->prepare(<<<'SQL'
SELECT octet_length(t.manifest::text) + COALESCE(octet_length(t.mark_png), 0)
     + COALESCE((SELECT SUM(octet_length(f.bytes)) FROM installation_theme_files f WHERE f.revision = t.revision), 0)
FROM installation_themes t WHERE t.revision = :revision
SQL);
        $total->execute(['revision' => $package->revision]);
        if ((int) $total->fetchColumn() > ThemePackageLimits::ARCHIVE_UNCOMPRESSED_BYTES) {
            throw new ThemePackageRefused([new ThemeProblem('theme package', 'is larger than '
                . intdiv(ThemePackageLimits::ARCHIVE_UNCOMPRESSED_BYTES, 1024 * 1024)
                . ' MB once stored (theme.json, the mark as PNG and every font and licence count)')]);
        }
    }

    /** Removes the active theme, if any. Call inside a transaction, after lockSettings(). */
    public function remove(?string $previous, int $actorId): void
    {
        $this->point(null, $actorId);
        $this->delete($previous);
    }

    /** A font or licence of the active theme, or null when the revision isn't active or the file doesn't exist. */
    public function file(string $revision, string $kind, int $ordinal): ?string
    {
        $statement = $this->pdo->prepare(<<<'SQL'
SELECT f.bytes FROM installation_theme_files f
JOIN system_settings s ON s.id = 1 AND s.installation_theme_revision = f.revision
WHERE f.revision = :revision AND f.kind = :kind AND f.ordinal = :ordinal
SQL);
        $statement->bindValue(':revision', $revision);
        $statement->bindValue(':kind', $kind);
        $statement->bindValue(':ordinal', $ordinal, PDO::PARAM_INT);
        $statement->execute();

        return self::bytes($statement->fetchColumn());
    }

    /** The active theme's mark, or null when the revision isn't active or the theme has none. */
    public function mark(string $revision): ?string
    {
        $statement = $this->pdo->prepare(<<<'SQL'
SELECT t.mark_png FROM installation_themes t
JOIN system_settings s ON s.id = 1 AND s.installation_theme_revision = t.revision
WHERE t.revision = :revision
SQL);
        $statement->execute(['revision' => $revision]);

        return self::bytes($statement->fetchColumn());
    }

    /**
     * Everything stored for the active theme, for the admin download.
     *
     * @return array{manifest: array<mixed>, files: list<StoredFile>, mark: ?string}|null
     */
    public function activePackage(): ?array
    {
        $statement = $this->pdo->query(<<<'SQL'
SELECT t.revision, t.manifest::text AS manifest, t.mark_png
FROM installation_themes t JOIN system_settings s ON s.id = 1 AND s.installation_theme_revision = t.revision
SQL);
        $row = $statement === false ? false : $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $files = [];
        $statement = $this->pdo->prepare('SELECT kind, ordinal, path, bytes FROM installation_theme_files WHERE revision = :revision ORDER BY kind, ordinal');
        $statement->execute(['revision' => $row['revision']]);
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $file) {
            $kind = $file['kind'] === 'font' ? 'font' : 'license';
            $files[] = new StoredFile($kind, (int) $file['ordinal'], (string) $file['path'],
                self::bytes($file['bytes']) ?? throw new RuntimeException('A stored theme file is unreadable.'));
        }

        return ['manifest' => self::decode((string) $row['manifest']), 'files' => $files, 'mark' => self::bytes($row['mark_png'])];
    }

    private function point(?string $revision, int $actorId): void
    {
        $statement = $this->pdo->prepare('UPDATE system_settings SET installation_theme_revision = :revision, installation_theme_updated_at = clock_timestamp(), installation_theme_updated_by = :actor WHERE id = 1');
        $statement->bindValue(':revision', $revision, $revision === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $statement->bindValue(':actor', $actorId, PDO::PARAM_INT);
        $statement->execute();
    }

    private function delete(?string $revision): void
    {
        if ($revision !== null) {
            $this->pdo->prepare('DELETE FROM installation_themes WHERE revision = :revision')->execute(['revision' => $revision]);
        }
    }

    /** @return array<mixed> */
    private static function decode(string $json): array
    {
        try {
            $value = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('The stored theme manifest is unreadable.', 0, $exception);
        }

        return is_array($value) ? $value : throw new RuntimeException('The stored theme manifest is not an object.');
    }

    private static function bytes(mixed $value): ?string
    {
        if (is_resource($value)) {
            $value = stream_get_contents($value);
        }

        return is_string($value) ? $value : null;
    }
}
