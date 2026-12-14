-- Search engines (#504): whether the public pages may be indexed, chosen per installation.
-- 'index': the public pages may be indexed; ChitChat serves robots.txt and sitemap.xml.
-- 'keep_out': every page asks not to be indexed.
-- NULL: not chosen yet. An existing installation keeps its public pages as they were until an
-- administrator chooses; there is no way back to NULL.
ALTER TABLE system_settings
    ADD COLUMN search_engines TEXT NULL
        CONSTRAINT system_settings_search_engines_check CHECK (search_engines IN ('index', 'keep_out')),
    ADD COLUMN search_engine_extra_paths TEXT[] NOT NULL DEFAULT '{}'
        CONSTRAINT system_settings_search_engine_extra_paths_check CHECK (cardinality(search_engine_extra_paths) <= 10);

COMMENT ON COLUMN system_settings.search_engines IS
    'index, keep_out, or NULL (not chosen: the public pages behave as before #504).';
COMMENT ON COLUMN system_settings.search_engine_extra_paths IS
    'Same-origin pages the web server serves beside ChitChat, for the sitemap (#504). ChitChat adds no headers to them.';

-- A new installation (no accounts yet) starts kept out.
UPDATE system_settings SET search_engines = 'keep_out' WHERE NOT EXISTS (SELECT 1 FROM users);
