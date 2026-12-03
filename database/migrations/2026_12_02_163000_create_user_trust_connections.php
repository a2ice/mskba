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
            throw new \RuntimeException('Unsupported database for directed trust storage.');
        }

        Schema::create('user_trust_connections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('trusted_user_id')->constrained('users')->cascadeOnDelete();
            $table->timestampTz('removed_at')->nullable();
            $table->timestampsTz();
            $table->unique(['owner_user_id', 'trusted_user_id'], 'user_trust_connections_pair_unique');
            $table->index(['trusted_user_id', 'removed_at', 'owner_user_id'], 'user_trust_connections_reverse_idx');
            $table->index(['owner_user_id', 'removed_at'], 'user_trust_connections_owner_idx');
        });

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE user_trust_connections ADD CONSTRAINT user_trust_connections_distinct_users CHECK (owner_user_id <> trusted_user_id)');
        } else {
            foreach (['INSERT', 'UPDATE'] as $operation) {
                $name = 'user_trust_connections_distinct_'.strtolower($operation);
                DB::unprepared("CREATE TRIGGER {$name} BEFORE {$operation} ON user_trust_connections
                    WHEN NEW.owner_user_id = NEW.trusted_user_id
                    BEGIN SELECT RAISE(ABORT, 'Trust requires distinct users'); END");
            }
        }

        Schema::create('user_trust_connection_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('connection_id')->constrained('user_trust_connections')->cascadeOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 32);
            $table->string('event_key', 128);
            $table->string('source_type', 64)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('reason', 255);
            $table->timestampTz('occurred_at');
            $table->unique(['connection_id', 'event_key'], 'user_trust_events_idempotency_unique');
            $table->index(['connection_id', 'occurred_at', 'id'], 'user_trust_events_history_idx');
            $table->index(['source_type', 'source_id'], 'user_trust_events_source_idx');
        });
    }

    public function down(): void
    {
        // History cannot be discarded by an ordinary rollback after activation.
        if (DB::table('user_trust_connection_events')->exists() || DB::table('user_trust_connections')->exists()) {
            throw new \RuntimeException('Directed trust history must be preserved.');
        }

        Schema::dropIfExists('user_trust_connection_events');
        Schema::dropIfExists('user_trust_connections');
    }
};
