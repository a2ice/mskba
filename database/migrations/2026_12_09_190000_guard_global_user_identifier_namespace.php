<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('CREATE INDEX users_username_identifier_lookup ON users (lower(trim(username)))');
        DB::unprepared('CREATE INDEX users_nickname_identifier_lookup ON users (lower(trim(nickname)))');

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION mskba_guard_user_identifier_namespace()
                RETURNS trigger LANGUAGE plpgsql VOLATILE AS $$
                DECLARE
                    identifier_value text;
                    candidates text[];
                BEGIN
                    IF TG_OP = 'INSERT' THEN
                        candidates := ARRAY[NEW.username, NEW.nickname]::text[];
                    ELSE
                        -- Existing collisions may be resolved without rewriting
                        -- unrelated data or blocking an ordinary profile update.
                        candidates := ARRAY[
                            CASE WHEN lower(trim(NEW.username)) IS DISTINCT FROM lower(trim(OLD.username)) THEN NEW.username END,
                            CASE WHEN lower(trim(NEW.nickname)) IS DISTINCT FROM lower(trim(OLD.nickname)) THEN NEW.nickname END
                        ]::text[];
                    END IF;

                    FOR identifier_value IN
                        SELECT DISTINCT lower(trim(value))
                        FROM unnest(candidates) AS names(value)
                        WHERE value IS NOT NULL AND trim(value) <> ''
                        ORDER BY 1
                    LOOP
                        -- Share the existing reservation/deletion lock namespace.
                        -- Under READ COMMITTED the following VOLATILE query sees
                        -- the preceding transaction after the lock is acquired.
                        PERFORM pg_advisory_xact_lock(hashtextextended('user-identifier:' || identifier_value, 0));
                        IF EXISTS (
                            SELECT 1 FROM users AS existing
                            WHERE existing.id IS DISTINCT FROM NEW.id
                              AND COALESCE(existing.canonical_user_id, existing.id)
                                  IS DISTINCT FROM COALESCE(NEW.canonical_user_id, NEW.id)
                              AND (lower(trim(existing.username)) = identifier_value
                                   OR lower(trim(existing.nickname)) = identifier_value)
                        ) THEN
                            RAISE EXCEPTION 'User identifier is already in use'
                                USING ERRCODE = '23505', CONSTRAINT = 'users_identifier_namespace';
                        END IF;
                    END LOOP;
                    RETURN NEW;
                END;
                $$;

                CREATE TRIGGER mskba_guard_user_identifier_namespace
                BEFORE INSERT OR UPDATE OF username, nickname ON users
                FOR EACH ROW EXECUTE FUNCTION mskba_guard_user_identifier_namespace();
                SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            foreach (['INSERT' => 'insert', 'UPDATE OF username, nickname' => 'update'] as $event => $suffix) {
                $usernameChanged = $suffix === 'insert' ? '1' : 'lower(trim(NEW.username)) IS NOT lower(trim(OLD.username))';
                $nicknameChanged = $suffix === 'insert' ? '1' : 'lower(trim(NEW.nickname)) IS NOT lower(trim(OLD.nickname))';

                DB::unprepared("CREATE TRIGGER mskba_guard_user_identifier_namespace_{$suffix}
                    BEFORE {$event} ON users
                    WHEN EXISTS (
                        SELECT 1 FROM users AS existing
                        WHERE existing.id IS NOT NEW.id
                          AND COALESCE(existing.canonical_user_id, existing.id)
                              IS NOT COALESCE(NEW.canonical_user_id, NEW.id)
                          AND (
                              (({$usernameChanged}) AND trim(NEW.username) <> ''
                               AND lower(trim(NEW.username)) IN (lower(trim(existing.username)), lower(trim(existing.nickname))))
                              OR
                              (({$nicknameChanged}) AND trim(NEW.nickname) <> ''
                               AND lower(trim(NEW.nickname)) IN (lower(trim(existing.username)), lower(trim(existing.nickname))))
                          )
                    )
                    BEGIN SELECT RAISE(ABORT, 'UNIQUE constraint failed: users.identifier_namespace'); END");
            }
        } else {
            throw new RuntimeException('Unsupported database for the global user identifier namespace.');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER mskba_guard_user_identifier_namespace ON users; DROP FUNCTION mskba_guard_user_identifier_namespace();');
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared('DROP TRIGGER mskba_guard_user_identifier_namespace_insert; DROP TRIGGER mskba_guard_user_identifier_namespace_update;');
        }
        DB::unprepared('DROP INDEX users_username_identifier_lookup');
        DB::unprepared('DROP INDEX users_nickname_identifier_lookup');
    }
};
