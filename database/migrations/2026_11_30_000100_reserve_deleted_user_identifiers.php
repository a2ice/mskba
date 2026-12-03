<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reserved_usernames', function (Blueprint $table): void {
            $table->string('identifier')->primary();
        });

        // Both login and nickname resolve public profile URLs. A hard deletion
        // must not allow either identifier to be reassigned to another person.
        // No backfill: existing soft-deleted users retain their original rows.
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION mskba_guard_reserved_user_identifier()
                RETURNS trigger LANGUAGE plpgsql AS $$
                DECLARE
                    identifier_value text;
                BEGIN
                    FOR identifier_value IN
                        SELECT DISTINCT lower(trim(value))
                        FROM unnest(ARRAY[NEW.username, NEW.nickname]::text[]) AS names(value)
                        WHERE value IS NOT NULL AND trim(value) <> ''
                        ORDER BY 1
                    LOOP
                        PERFORM pg_advisory_xact_lock(hashtextextended('user-identifier:' || identifier_value, 0));
                        IF EXISTS (SELECT 1 FROM reserved_usernames WHERE identifier = identifier_value) THEN
                            RAISE EXCEPTION 'User identifier is reserved' USING ERRCODE = '23505', CONSTRAINT = 'reserved_usernames_pkey';
                        END IF;
                    END LOOP;
                    RETURN NEW;
                END;
                $$;

                CREATE OR REPLACE FUNCTION mskba_reserve_deleted_user_identifier()
                RETURNS trigger LANGUAGE plpgsql AS $$
                DECLARE
                    identifier_value text;
                BEGIN
                    FOR identifier_value IN
                        SELECT DISTINCT lower(trim(value))
                        FROM unnest(ARRAY[OLD.username, OLD.nickname]::text[]) AS names(value)
                        WHERE value IS NOT NULL AND trim(value) <> ''
                        ORDER BY 1
                    LOOP
                        PERFORM pg_advisory_xact_lock(hashtextextended('user-identifier:' || identifier_value, 0));
                        INSERT INTO reserved_usernames(identifier) VALUES(identifier_value)
                        ON CONFLICT DO NOTHING;
                    END LOOP;
                    RETURN OLD;
                END;
                $$;

                CREATE TRIGGER mskba_guard_reserved_user_identifier
                BEFORE INSERT OR UPDATE OF username, nickname ON users
                FOR EACH ROW EXECUTE FUNCTION mskba_guard_reserved_user_identifier();

                CREATE TRIGGER mskba_reserve_deleted_user_identifier
                BEFORE DELETE ON users
                FOR EACH ROW EXECUTE FUNCTION mskba_reserve_deleted_user_identifier();
                SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            foreach (['INSERT' => 'insert', 'UPDATE OF username, nickname' => 'update'] as $event => $suffix) {
                DB::unprepared("CREATE TRIGGER mskba_guard_reserved_user_identifier_{$suffix}
                    BEFORE {$event} ON users
                    WHEN EXISTS (SELECT 1 FROM reserved_usernames
                        WHERE identifier IN (lower(trim(NEW.username)), lower(trim(NEW.nickname))))
                    BEGIN SELECT RAISE(ABORT, 'UNIQUE constraint failed: reserved_usernames.identifier'); END");
            }

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER mskba_reserve_deleted_user_identifier
                BEFORE DELETE ON users
                BEGIN
                    INSERT OR IGNORE INTO reserved_usernames(identifier)
                    SELECT lower(trim(OLD.username)) WHERE OLD.username IS NOT NULL AND trim(OLD.username) <> '';
                    INSERT OR IGNORE INTO reserved_usernames(identifier)
                    SELECT lower(trim(OLD.nickname)) WHERE OLD.nickname IS NOT NULL AND trim(OLD.nickname) <> '';
                END;
                SQL);
        } else {
            throw new \RuntimeException('Unsupported database for user identifier reservations.');
        }
    }

    public function down(): void
    {
        // A rollback must not silently release any reserved public identifier.
        if (DB::table('reserved_usernames')->exists()) {
            throw new \RuntimeException('Cannot roll back existing user identifier reservations.');
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER mskba_guard_reserved_user_identifier ON users; DROP TRIGGER mskba_reserve_deleted_user_identifier ON users; DROP FUNCTION mskba_guard_reserved_user_identifier(); DROP FUNCTION mskba_reserve_deleted_user_identifier();');
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared('DROP TRIGGER mskba_guard_reserved_user_identifier_insert; DROP TRIGGER mskba_guard_reserved_user_identifier_update; DROP TRIGGER mskba_reserve_deleted_user_identifier;');
        }
        Schema::dropIfExists('reserved_usernames');
    }
};
