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
    ADD COLUMN upload_trust_provider_synced_at TIMESTAMPTZ NULL,
    ADD COLUMN sign_ins_revoked_at TIMESTAMPTZ NULL,
    ADD CONSTRAINT users_upload_trust_steward_decided CHECK (
        (upload_trust_steward IS NULL) = (upload_trust_steward_at IS NULL)
    );

COMMENT ON COLUMN users.upload_trust_steward IS
    'Steward upload trust (#496): NULL undecided (created while uploads needed no trust), TRUE trusted, FALSE not. Switching "Uploads need trust" on decides every undecided member.';
COMMENT ON COLUMN users.upload_trust_provider_at IS
    'Set while a sign-in provider grants uploads (the NETWORK XXIII chitchat-uploads grant), synced at each sign-in or step-up with it and cleared by bin/chitchat-revoke (#496).';

COMMENT ON COLUMN users.upload_trust_provider_synced_at IS
    'When the provider last answered for this account''s upload grant (a sync, sign-up, link, unlink, forget or revoke). Switching "Uploads need trust" on gives provider trust only to linked accounts never answered for (#496).';
COMMENT ON COLUMN users.sign_ins_revoked_at IS
    'When bin/chitchat-revoke last withdrew the provider''s access grant (#496). A second-factor step or app sign-in that started before it cannot finish; a fresh sign-in afterwards works.';

-- A login ended by bin/chitchat-revoke (#496): its holder is told nothing about another device.
ALTER TABLE login_sessions DROP CONSTRAINT login_sessions_revoked_reason_check;
ALTER TABLE login_sessions ADD CONSTRAINT login_sessions_revoked_reason_check
    CHECK (revoked_reason IN ('revoked', 'signed_out', 'replaced', 'evicted', 'invalidated', 'idle', 'provider_revoked'));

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
