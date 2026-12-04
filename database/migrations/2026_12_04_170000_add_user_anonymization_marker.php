<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestampTz('anonymized_at')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION mskba_guard_user_anonymization() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        IF OLD.anonymized_at IS NOT NULL THEN
                            RAISE EXCEPTION 'Anonymized user identity must be retained' USING ERRCODE = '23514';
                        END IF;
                        RETURN OLD;
                    END IF;
                    IF TG_OP = 'UPDATE' AND OLD.anonymized_at IS NOT NULL
                        AND (NEW.anonymized_at IS DISTINCT FROM OLD.anonymized_at
                            OR NEW.username IS DISTINCT FROM OLD.username
                            OR NEW.nickname IS DISTINCT FROM OLD.nickname) THEN
                        RAISE EXCEPTION 'Anonymized user identity is immutable' USING ERRCODE = '23514';
                    END IF;
                    IF NEW.anonymized_at IS NOT NULL AND (
                        NEW.deleted_at IS NULL OR NEW.password IS NOT NULL OR NEW.remember_token IS NOT NULL
                        OR NEW.status IS DISTINCT FROM 'blocked' OR NEW.system_role IS DISTINCT FROM 'user'
                        OR NEW.canonical_user_id IS NOT NULL OR NEW.username IS NULL
                        OR NEW.nickname IS DISTINCT FROM NEW.username OR left(NEW.username, 8) <> 'deleted_'
                    ) THEN
                        RAISE EXCEPTION 'Invalid anonymized user state' USING ERRCODE = '23514';
                    END IF;
                    IF NEW.anonymized_at IS NULL THEN
                        IF TG_OP = 'INSERT' THEN
                            IF left(lower(trim(coalesce(NEW.username,''))), 8) = 'deleted_'
                                OR left(lower(trim(coalesce(NEW.nickname,''))), 8) = 'deleted_' THEN
                                RAISE EXCEPTION 'Reserved deleted identity namespace' USING ERRCODE = '23514';
                            END IF;
                        ELSE
                            IF (NEW.username IS DISTINCT FROM OLD.username AND left(lower(trim(coalesce(NEW.username,''))), 8) = 'deleted_')
                                OR (NEW.nickname IS DISTINCT FROM OLD.nickname AND left(lower(trim(coalesce(NEW.nickname,''))), 8) = 'deleted_') THEN
                                RAISE EXCEPTION 'Reserved deleted identity namespace' USING ERRCODE = '23514';
                            END IF;
                        END IF;
                    END IF;
                    RETURN NEW;
                END;
                $$;
                CREATE TRIGGER mskba_guard_user_anonymization BEFORE INSERT OR UPDATE OR DELETE ON users
                    FOR EACH ROW EXECUTE FUNCTION mskba_guard_user_anonymization();
                SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            $invalid = "(NEW.anonymized_at IS NOT NULL AND (
                NEW.deleted_at IS NULL OR NEW.password IS NOT NULL OR NEW.remember_token IS NOT NULL
                OR NEW.status IS NOT 'blocked' OR NEW.system_role IS NOT 'user'
                OR NEW.canonical_user_id IS NOT NULL OR NEW.username IS NULL
                OR NEW.nickname IS NOT NEW.username OR substr(NEW.username, 1, 8) <> 'deleted_'))";
            $login = "substr(lower(trim(coalesce(NEW.username,''))), 1, 8) = 'deleted_'";
            $nickname = "substr(lower(trim(coalesce(NEW.nickname,''))), 1, 8) = 'deleted_'";
            DB::unprepared("CREATE TRIGGER mskba_guard_user_anonymization_insert BEFORE INSERT ON users
                WHEN {$invalid} OR (NEW.anonymized_at IS NULL AND ({$login} OR {$nickname}))
                BEGIN SELECT RAISE(ABORT, 'Invalid anonymized user state or reserved namespace'); END");
            DB::unprepared("CREATE TRIGGER mskba_guard_user_anonymization_update BEFORE UPDATE ON users
                WHEN {$invalid}
                    OR (OLD.anonymized_at IS NOT NULL AND (NEW.anonymized_at IS NOT OLD.anonymized_at
                        OR NEW.username IS NOT OLD.username OR NEW.nickname IS NOT OLD.nickname))
                    OR (NEW.anonymized_at IS NULL AND ((NEW.username IS NOT OLD.username AND {$login})
                        OR (NEW.nickname IS NOT OLD.nickname AND {$nickname})))
                BEGIN SELECT RAISE(ABORT, 'Invalid anonymized user state or reserved namespace'); END");
            DB::unprepared("CREATE TRIGGER mskba_guard_user_anonymization_delete BEFORE DELETE ON users
                WHEN OLD.anonymized_at IS NOT NULL
                BEGIN SELECT RAISE(ABORT, 'Anonymized user identity must be retained'); END");
        } else {
            throw new RuntimeException('Unsupported database for user anonymization.');
        }
    }

    public function down(): void
    {
        if (DB::table('users')->whereNotNull('anonymized_at')->exists()) {
            throw new RuntimeException('Anonymized identity history must be preserved.');
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER mskba_guard_user_anonymization ON users; DROP FUNCTION mskba_guard_user_anonymization();');
        } else {
            foreach (['insert', 'update', 'delete'] as $event) {
                DB::unprepared("DROP TRIGGER mskba_guard_user_anonymization_{$event}");
            }
        }
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('anonymized_at'));
    }
};
