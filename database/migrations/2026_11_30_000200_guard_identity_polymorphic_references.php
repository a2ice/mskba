<?php

use App\Modules\Identity\Domain\Models\Profile;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @return array<string, array{string, string, bool}> */
    private function references(): array
    {
        return [
            'contacts' => ['contactable_type', 'contactable_id', false],
            'personal_access_tokens' => ['tokenable_type', 'tokenable_id', false],
            'wallets' => ['owner_type', 'owner_id', false],
            'media' => ['mediable_type', 'mediable_id', true],
        ];
    }

    public function up(): void
    {
        // This is a future-write invariant, not a repair or backfill of old data.
        // Lock the physical parent row even if it is soft deleted, so that a
        // delayed writer cannot recreate an orphan after hard deletion commits.
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION mskba_guard_identity_polymorphic_reference()
                RETURNS trigger LANGUAGE plpgsql AS $$
                DECLARE
                    parent_type text := to_jsonb(NEW)->>TG_ARGV[0];
                    parent_id bigint := (to_jsonb(NEW)->>TG_ARGV[1])::bigint;
                BEGIN
                    IF TG_OP = 'UPDATE' THEN
                        IF (to_jsonb(OLD)->>TG_ARGV[0]) IS NOT DISTINCT FROM parent_type
                           AND (to_jsonb(OLD)->>TG_ARGV[1]) IS NOT DISTINCT FROM parent_id::text THEN
                            RETURN NEW;
                        END IF;
                    END IF;

                    IF parent_type IN ('user', 'App\Modules\Identity\Domain\Models\User') THEN
                        PERFORM 1 FROM users WHERE id = parent_id FOR KEY SHARE;
                    ELSIF TG_ARGV[2] = 'profile'
                          AND parent_type IN ('profile', 'App\Modules\Identity\Domain\Models\Profile') THEN
                        PERFORM 1 FROM profiles WHERE id = parent_id FOR KEY SHARE;
                    ELSE
                        RETURN NEW;
                    END IF;

                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'Referenced identity record does not exist'
                            USING ERRCODE = '23503';
                    END IF;
                    RETURN NEW;
                END;
                $$;
                SQL);

            foreach ($this->references() as $table => [$type, $id, $profile]) {
                $mode = $profile ? 'profile' : 'user';
                DB::unprepared("CREATE TRIGGER mskba_guard_identity_reference BEFORE INSERT OR UPDATE OF {$type}, {$id} ON {$table}
                    FOR EACH ROW EXECUTE FUNCTION mskba_guard_identity_polymorphic_reference('{$type}', '{$id}', '{$mode}')");
            }

            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            foreach ($this->references() as $table => [$type, $id, $profile]) {
                $userClass = User::class;
                $profileClass = Profile::class;
                $missing = "(NEW.{$type} IN ('user', '{$userClass}') AND NOT EXISTS (SELECT 1 FROM users WHERE id = NEW.{$id}))";
                if ($profile) {
                    $missing .= " OR (NEW.{$type} IN ('profile', '{$profileClass}') AND NOT EXISTS (SELECT 1 FROM profiles WHERE id = NEW.{$id}))";
                }
                foreach (['insert', 'update'] as $event) {
                    $operation = $event === 'insert' ? 'INSERT' : "UPDATE OF {$type}, {$id}";
                    $changed = $event === 'insert' ? '1 = 1' : "(OLD.{$type} IS NOT NEW.{$type} OR OLD.{$id} IS NOT NEW.{$id})";
                    DB::unprepared("CREATE TRIGGER mskba_guard_identity_{$table}_{$event}
                        BEFORE {$operation} ON {$table}
                        WHEN ({$changed}) AND ({$missing})
                        BEGIN SELECT RAISE(ABORT, 'FOREIGN KEY constraint failed: identity reference'); END");
                }
            }

            return;
        }

        throw new RuntimeException('Unsupported database for identity reference protection.');
    }

    public function down(): void
    {
        foreach ($this->references() as $table => $_) {
            if (DB::getDriverName() === 'pgsql') {
                DB::unprepared("DROP TRIGGER mskba_guard_identity_reference ON {$table}");
            } elseif (DB::getDriverName() === 'sqlite') {
                foreach (['insert', 'update'] as $event) {
                    DB::unprepared("DROP TRIGGER mskba_guard_identity_{$table}_{$event}");
                }
            }
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION mskba_guard_identity_polymorphic_reference()');
        }
    }
};
