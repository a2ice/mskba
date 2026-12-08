<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('game_historical_corrections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('game_id')->constrained('games')->restrictOnDelete();
            $table->foreignId('invitation_id')->constrained('account_invitations')->restrictOnDelete();
            $table->foreignId('proposed_by_actor_id')->constrained('actors')->restrictOnDelete();
            $table->foreignId('confirmed_by_actor_id')->nullable()->constrained('actors')->restrictOnDelete();
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('base_version');
            $table->string('base_fingerprint', 64);
            $table->json('before_snapshot');
            $table->json('proposal');
            $table->json('after_snapshot')->nullable();
            $table->text('reason');
            $table->timestampTz('decided_at')->nullable();
            $table->timestamps();
            $table->index(['game_id', 'status']);
            $table->index(['invitation_id', 'game_id']);
        });
    }

    public function down(): void
    {
        if (DB::table('game_historical_corrections')->exists()) {
            throw new RuntimeException('Historical correction audit must not be discarded.');
        }
        Schema::dropIfExists('game_historical_corrections');
    }
};
