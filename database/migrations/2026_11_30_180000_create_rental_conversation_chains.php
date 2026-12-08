<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_conversation_chains', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('venue_booking_id')->nullable()->unique()->constrained('venue_bookings')->cascadeOnDelete();
            $table->foreignId('pre_request_id')->nullable()->unique()->constrained('venue_rental_pre_requests')->cascadeOnDelete();
            $table->json('nodes');
            $table->boolean('ready');
            $table->timestamps();
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE rental_conversation_chains ADD CONSTRAINT rental_chain_single_root CHECK ((venue_booking_id IS NULL) <> (pre_request_id IS NULL))');
        }

        Schema::create('rental_conversation_edges', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('chain_id')->constrained('rental_conversation_chains')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('from_role', 16);
            $table->string('to_role', 16);
            $table->timestamps();
            $table->unique(['chain_id', 'position']);
            $table->unique(['chain_id', 'from_role', 'to_role'], 'rental_chain_edge_pair_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_conversation_edges');
        Schema::dropIfExists('rental_conversation_chains');
    }
};
