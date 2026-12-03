-- Two sign-in page settings for an installation's own presentation (#429).
--
-- A short public description of the installation on the sign-in page, an optional
-- Super-Administrator setting. NULL, the default, shows nothing. Plain text: blank lines
-- separate paragraphs and a single line break is kept; the server stores what the
-- administrator typed with line endings normalised to \n and trimmed, at most 1000
-- characters. Its language marks the text for screen readers (WCAG 3.1.2).
ALTER TABLE system_settings
    ADD COLUMN sign_in_description TEXT NULL
        CHECK (sign_in_description IS NULL
            OR (char_length(sign_in_description) BETWEEN 1 AND 1000
                AND sign_in_description = btrim(sign_in_description, E' \t\n')
                AND position(E'\r' IN sign_in_description) = 0)),
    ADD COLUMN sign_in_description_lang VARCHAR(2) NOT NULL DEFAULT 'en'
        CHECK (sign_in_description_lang IN ('de', 'en')),
    -- Whether the lockup says "on ChitChat" under a renamed installation's name. TRUE, the
    -- default, keeps today's line; a Super-Administrator may hide it, like the name itself.
    ADD COLUMN show_platform_line BOOLEAN NOT NULL DEFAULT TRUE;
