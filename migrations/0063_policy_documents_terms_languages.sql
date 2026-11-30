-- Hosted legal notice and terms of service, and the language of hosted documents (#429).
--
-- * A new document, `terms`, with the same sources as the others.
-- * `legal_notice` may now be hosted, not only an external link.
-- * `terms` and `legal_notice` stay unversioned (version 0): nobody agrees to them and
--   nobody is told about them, so only `updated_at` moves.
-- * Every document has a language (default 'en', so existing documents don't change)
--   and, when hosted, an optional translation in the other language. The 64 KB limit
--   applies to each text separately.
--
-- 0041 created the table's CHECK constraints without names, so they are dropped by
-- looking them up rather than by guessing PostgreSQL's generated names, and re-added
-- with explicit names.
DO $$
DECLARE
    constraint_name text;
BEGIN
    FOR constraint_name IN
        SELECT conname FROM pg_constraint
        WHERE conrelid = 'policy_documents'::regclass AND contype = 'c'
    LOOP
        EXECUTE format('ALTER TABLE policy_documents DROP CONSTRAINT %I', constraint_name);
    END LOOP;
END;
$$;

ALTER TABLE policy_documents
    ADD COLUMN language VARCHAR(2) NOT NULL DEFAULT 'en',
    ADD COLUMN translation_markdown TEXT NULL,
    ADD COLUMN translation_language VARCHAR(2) NULL;

ALTER TABLE policy_documents
    ADD CONSTRAINT policy_documents_document_check
        CHECK (document IN ('rules', 'privacy', 'legal_notice', 'terms')),
    ADD CONSTRAINT policy_documents_source_check
        CHECK (source IN ('none', 'hosted', 'external')),
    ADD CONSTRAINT policy_documents_version_check
        CHECK (version >= 0),
    ADD CONSTRAINT policy_documents_source_fields_check
        CHECK ((source = 'none' AND markdown IS NULL AND url IS NULL)
            OR (source = 'hosted' AND markdown IS NOT NULL AND url IS NULL)
            OR (source = 'external' AND markdown IS NULL AND url IS NOT NULL)),
    ADD CONSTRAINT policy_documents_published_version_check
        CHECK (source = 'none' OR document IN ('legal_notice', 'terms') OR version > 0),
    ADD CONSTRAINT policy_documents_markdown_size_check
        CHECK (markdown IS NULL OR octet_length(markdown) <= 65536),
    ADD CONSTRAINT policy_documents_language_check
        CHECK (language IN ('de', 'en')),
    ADD CONSTRAINT policy_documents_translation_language_check
        CHECK (translation_language IS NULL OR translation_language IN ('de', 'en')),
    ADD CONSTRAINT policy_documents_translation_fields_check
        CHECK ((translation_markdown IS NULL) = (translation_language IS NULL)),
    ADD CONSTRAINT policy_documents_translation_hosted_check
        CHECK (translation_markdown IS NULL OR source = 'hosted'),
    ADD CONSTRAINT policy_documents_translation_other_language_check
        CHECK (translation_language IS NULL OR translation_language <> language),
    ADD CONSTRAINT policy_documents_translation_size_check
        CHECK (translation_markdown IS NULL OR octet_length(translation_markdown) <= 65536);

INSERT INTO policy_documents (document) VALUES ('terms');
