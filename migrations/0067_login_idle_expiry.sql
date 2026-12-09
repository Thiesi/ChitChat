-- Idle expiry for registered logins (#489). A sign-in unused for SESSION_IDLE_DAYS ends in the
-- registry too, whether or not PHP's session garbage collection ever deletes its session.
--
-- idle_expires_at is the only rule: requests, push delivery and the session list all compare
-- it with clock_timestamp(). Each touch and each issued login stamp it as last use plus the
-- configured period plus five minutes' grace (last_seen_at is written at most every five
-- minutes); the confirmed maintenance sweep re-stamps it with the current setting.
--
-- The backfill uses 365 days, the setting's maximum, so this migration can never end a login
-- earlier than the installation's real setting would. Existing logins get the real period at
-- their next use, or at the first confirmed sweep.
ALTER TABLE login_sessions ADD COLUMN idle_expires_at timestamptz;
UPDATE login_sessions SET idle_expires_at = last_seen_at + interval '365 days 5 minutes';
ALTER TABLE login_sessions
    ALTER COLUMN idle_expires_at SET DEFAULT clock_timestamp() + interval '30 days 5 minutes',
    ALTER COLUMN idle_expires_at SET NOT NULL;
CREATE INDEX login_sessions_active_idle ON login_sessions(idle_expires_at) WHERE revoked_at IS NULL;

-- Why a login ended. NULL on rows retired before this migration means the old behaviour
-- (session_revoked). Only 'idle' changes what a holder is told: authentication_required, never
-- "signed out from another device". A row keeps the first reason it was given.
ALTER TABLE login_sessions ADD COLUMN revoked_reason text
    CHECK (revoked_reason IN ('revoked', 'signed_out', 'replaced', 'evicted', 'invalidated', 'idle')),
    ADD CONSTRAINT login_sessions_reason_needs_revocation CHECK (revoked_reason IS NULL OR revoked_at IS NOT NULL);

-- The first real sweep deletes the push subscriptions of logins that are long dead, and that
-- needs the owner's decision. Maintenance only counts idle logins until an operator confirms
-- the sweep once (bin/maintenance-cleanup --confirm-idle-login-sweep). A new installation has
-- nothing to delete, so it starts confirmed.
ALTER TABLE system_settings ADD COLUMN idle_login_sweep_confirmed_at timestamptz;
UPDATE system_settings SET idle_login_sweep_confirmed_at = clock_timestamp()
WHERE NOT EXISTS (SELECT 1 FROM login_sessions);

CREATE OR REPLACE FUNCTION invalidate_registered_logins() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.session_version IS DISTINCT FROM OLD.session_version
       OR NEW.account_state IS DISTINCT FROM OLD.account_state THEN
        PERFORM id FROM login_sessions WHERE user_id = NEW.id ORDER BY id FOR UPDATE;
        UPDATE login_sessions
        SET revoked_reason = CASE WHEN revoked_at IS NULL THEN 'invalidated' ELSE revoked_reason END,
            revoked_at = COALESCE(revoked_at, clock_timestamp())
        WHERE user_id = NEW.id;
        DELETE FROM push_subscriptions WHERE user_id = NEW.id;
    END IF;
    RETURN NEW;
END;
$$;
