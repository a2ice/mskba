<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['pgsql', 'sqlite'], true)) {
            throw new \RuntimeException('Unsupported database for RSVP source ownership.');
        }

        Schema::table('telegram_event_polls', function (Blueprint $table): void {
            $table->string('terms_hash', 64)->nullable();
        });

        Schema::create('event_participant_rsvp_sources', function (Blueprint $table): void {
            $table->foreignId('participant_id')->primary()->constrained('event_participants')->cascadeOnDelete();
            $table->string('source', 32);
            $table->unsignedInteger('confirmation_version');
            $table->string('terms_hash', 64);
            $table->json('vote_ids');
            $table->timestampTz('applied_at');
        });

        // Any actual write, including a bulk update, revokes previous ownership.
        // The authorized poll writer may re-establish it only after its domain
        // change, in the same transaction. No existing RSVP is backfilled.
        if ($driver === 'pgsql') {
            // migrate:fresh removes tables/triggers, but standalone PG functions survive.
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION mskba_revoke_rsvp_source() RETURNS trigger LANGUAGE plpgsql AS $rsvp_source$
                BEGIN
                    DELETE FROM event_participant_rsvp_sources WHERE participant_id = OLD.id;
                    RETURN NEW;
                END;
                $rsvp_source$;
                CREATE TRIGGER mskba_revoke_rsvp_source AFTER UPDATE ON event_participants
                    FOR EACH ROW EXECUTE FUNCTION mskba_revoke_rsvp_source();
                SQL);
        } else {
            DB::unprepared('CREATE TRIGGER mskba_revoke_rsvp_source AFTER UPDATE ON event_participants
                BEGIN DELETE FROM event_participant_rsvp_sources WHERE participant_id = OLD.id; END');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS mskba_revoke_rsvp_source ON event_participants; DROP FUNCTION IF EXISTS mskba_revoke_rsvp_source();');
        } else {
            DB::unprepared('DROP TRIGGER IF EXISTS mskba_revoke_rsvp_source');
        }

        Schema::dropIfExists('event_participant_rsvp_sources');
        Schema::table('telegram_event_polls', function (Blueprint $table): void {
            $table->dropColumn('terms_hash');
        });
    }
};
