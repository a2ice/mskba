<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('venue_external_rental_claims', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('venue_id')->constrained()->restrictOnDelete();
            $table->foreignId('venue_court_id')->constrained()->restrictOnDelete();
            $table->foreignId('requester_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('created_by_actor_id')->constrained('actors')->restrictOnDelete();
            $table->uuid('idempotency_key');
            $table->string('payload_hash', 64);
            $table->string('scope', 20);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->string('status', 20)->default('pending');
            $table->string('channel', 50)->nullable();
            $table->text('comment')->nullable();
            $table->foreignId('external_rental_record_id')->nullable()->unique()->constrained('venue_external_rental_records')->restrictOnDelete();
            $table->foreignId('reviewed_by_actor_id')->nullable()->constrained('actors')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_reason')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['requester_user_id', 'idempotency_key'], 'external_claim_idempotency');
            $table->index(['venue_court_id', 'status', 'starts_at'], 'external_claim_interval');
        });
        Schema::create('venue_external_rental_claim_files', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('claim_id')->constrained('venue_external_rental_claims')->restrictOnDelete();
            $table->foreignId('uploaded_by_actor_id')->constrained('actors')->restrictOnDelete();
            $table->string('path');
            $table->string('name');
            $table->string('mime', 100);
            $table->unsignedInteger('size');
            $table->foreignId('message_id')->nullable()->unique()->constrained('rental_conversation_messages')->restrictOnDelete();
            $table->uuid('client_id')->nullable();
            $table->string('content_hash', 64)->nullable();
            $table->foreignId('evidence_by_actor_id')->nullable()->constrained('actors')->restrictOnDelete();
            $table->timestamp('evidence_at')->nullable();
            $table->unique(['claim_id', 'uploaded_by_actor_id', 'client_id'], 'external_claim_file_client');
            $table->timestamps();
        });
        Schema::create('venue_external_rental_claim_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('claim_id')->constrained('venue_external_rental_claims')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('actors')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('status', 20);
            $table->string('channel', 50)->nullable();
            $table->text('comment')->nullable();
            $table->text('review_reason')->nullable();
            $table->timestamp('created_at');
            $table->unique(['claim_id', 'version']);
        });
        Schema::table('rental_conversation_chains', function (Blueprint $table): void {
            $table->foreignId('external_claim_id')->nullable()->unique()->constrained('venue_external_rental_claims')->restrictOnDelete();
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE rental_conversation_chains DROP CONSTRAINT rental_chain_single_root');
            DB::statement('ALTER TABLE rental_conversation_chains ADD CONSTRAINT rental_chain_single_root CHECK ((venue_booking_id IS NOT NULL)::int + (pre_request_id IS NOT NULL)::int + (external_claim_id IS NOT NULL)::int = 1)');
        }
    }

    public function down(): void
    {
        // Never discard evidence or conversations during a rollback.
        if (DB::table('venue_external_rental_claims')->exists()) {
            throw new RuntimeException('External rental claims exist; migrate their data before rollback.');
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE rental_conversation_chains DROP CONSTRAINT rental_chain_single_root');
            DB::statement('ALTER TABLE rental_conversation_chains ADD CONSTRAINT rental_chain_single_root CHECK ((venue_booking_id IS NULL) <> (pre_request_id IS NULL))');
        }
        Schema::table('rental_conversation_chains', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('external_claim_id');
        });
        Schema::dropIfExists('venue_external_rental_claim_revisions');
        Schema::dropIfExists('venue_external_rental_claim_files');
        Schema::dropIfExists('venue_external_rental_claims');
    }
};
