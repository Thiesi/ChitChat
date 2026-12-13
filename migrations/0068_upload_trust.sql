-- Uploads can require a trusted account (#496). Off by default: nothing changes until an
-- administrator switches "Uploads need trust" on. The migration writes no trust; switching
-- the setting on decides every member account that is still undecided at that moment.
ALTER TABLE system_settings
    ADD COLUMN uploads_need_trust BOOLEAN NOT NULL DEFAULT FALSE;

COMMENT ON COLUMN system_settings.uploads_need_trust IS
    'While true, only trusted accounts may upload attachments or a profile picture (#496).';

ALTER TABLE users
    ADD COLUMN upload_trust_steward BOOLEAN NULL,
    ADD COLUMN upload_trust_steward_at TIMESTAMPTZ NULL,
    ADD COLUMN upload_trust_steward_by BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    ADD COLUMN upload_trust_provider_at TIMESTAMPTZ NULL,
    ADD CONSTRAINT users_upload_trust_steward_decided CHECK (
        (upload_trust_steward IS NULL) = (upload_trust_steward_at IS NULL)
    );

COMMENT ON COLUMN users.upload_trust_steward IS
    'Steward upload trust (#496): NULL undecided (created while uploads needed no trust), TRUE trusted, FALSE not. Switching "Uploads need trust" on decides every undecided member.';
COMMENT ON COLUMN users.upload_trust_provider_at IS
    'Set while a sign-in provider grants uploads (the NETWORK XXIII chitchat-uploads grant), synced at each sign-in or step-up with it and cleared by bin/chitchat-revoke (#496).';

-- uploads_allowed_changed tells a connection to re-read session.php (#496).
ALTER TABLE realtime_events
    DROP CONSTRAINT IF EXISTS realtime_events_event_type_check;
ALTER TABLE realtime_events
    ADD CONSTRAINT realtime_events_event_type_check CHECK (event_type IN (
        'room_message',
        'message_deleted',
        'ping',
        'room_broadcast',
        'global_broadcast',
        'forced_logout',
        'presence_changed',
        'direct_message',
        'message_reaction_changed',
        'rooms_changed',
        'typing',
        'user_renamed',
        'uploads_allowed_changed'
    ));
