-- Sign-in with the NetWork XXIII central login (#441): a third fixed OpenID
-- Connect provider, `networkxxiii`. As for Google and Twitch, only the provider
-- and its subject identifier are stored.
--
-- 0031 and 0049 created the provider checks without names, so they are found by
-- table and definition rather than by guessing PostgreSQL's generated names, and
-- re-added with explicit names.
DO $$
DECLARE
    target record;
    dropped integer := 0;
BEGIN
    FOR target IN
        SELECT conrelid::regclass AS table_name, conname
        FROM pg_constraint
        WHERE contype = 'c'
          AND conrelid IN ('user_identities'::regclass, 'oidc_signing_keys'::regclass, 'native_auth_transactions'::regclass)
          AND pg_get_constraintdef(oid) LIKE '%provider%'
          AND pg_get_constraintdef(oid) LIKE '%twitch%'
    LOOP
        EXECUTE format('ALTER TABLE %s DROP CONSTRAINT %I', target.table_name, target.conname);
        dropped := dropped + 1;
    END LOOP;
    -- One each from 0031 (two tables) and 0049. Anything else means a hand-edited
    -- schema, which would keep a check that refuses networkxxiii: stop here instead.
    IF dropped <> 3 THEN
        RAISE EXCEPTION 'Expected to replace 3 sign-in provider checks, found %', dropped;
    END IF;
END;
$$;

ALTER TABLE user_identities
    ADD CONSTRAINT user_identities_provider_check
        CHECK (provider IN ('google', 'twitch', 'networkxxiii'));

ALTER TABLE oidc_signing_keys
    ADD CONSTRAINT oidc_signing_keys_provider_check
        CHECK (provider IN ('google', 'twitch', 'networkxxiii'));

ALTER TABLE native_auth_transactions
    ADD CONSTRAINT native_auth_transactions_provider_check
        CHECK (provider IN ('google', 'twitch', 'networkxxiii'));
