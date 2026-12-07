-- Installation themes (#462): one active theme at most, stored in the database like the
-- installation icon, so it travels with the ordinary backup. The manifest is the validator's
-- re-serialised values, never the uploaded text. Files keep their validated package paths so
-- the admin download can rebuild the package. The total size is enforced by the repository
-- inside the upload transaction: a CHECK only sees one row.
CREATE TABLE installation_themes (
    revision text PRIMARY KEY CHECK (revision ~ '^[0-9a-f]{64}$'),
    manifest jsonb NOT NULL CHECK (jsonb_typeof(manifest) = 'object'),
    mark_png bytea CHECK (mark_png IS NULL OR octet_length(mark_png) BETWEEN 1 AND 2097152),
    uploaded_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    -- Attribution is an ID, not a username snapshot, as for installation icons.
    uploaded_by bigint CHECK (uploaded_by > 0)
);

CREATE TABLE installation_theme_files (
    revision text NOT NULL REFERENCES installation_themes(revision) ON DELETE CASCADE,
    ordinal smallint NOT NULL CHECK (ordinal BETWEEN 1 AND 6),
    kind text NOT NULL CHECK (kind IN ('font', 'license')),
    path text NOT NULL CHECK (path ~ '^(fonts|licenses)/[a-z0-9][a-z0-9._-]*$' AND length(path) <= 120),
    min_weight smallint CHECK (min_weight BETWEEN 100 AND 900),
    max_weight smallint CHECK (max_weight BETWEEN 100 AND 900),
    bytes bytea NOT NULL,
    PRIMARY KEY (revision, kind, ordinal),
    UNIQUE (revision, path),
    CHECK ((kind = 'font' AND min_weight IS NOT NULL AND max_weight IS NOT NULL AND min_weight <= max_weight
            AND octet_length(bytes) BETWEEN 1 AND 1048576)
        OR (kind = 'license' AND min_weight IS NULL AND max_weight IS NULL AND ordinal <= 3
            AND octet_length(bytes) BETWEEN 1 AND 102400))
);

ALTER TABLE system_settings ADD COLUMN installation_theme_revision text
    REFERENCES installation_themes(revision);
ALTER TABLE system_settings ADD COLUMN installation_theme_updated_at timestamptz,
    ADD COLUMN installation_theme_updated_by bigint CHECK (installation_theme_updated_by > 0);
