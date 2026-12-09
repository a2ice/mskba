<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_invitation_link_visits', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('event_invitation_link_id')->constrained('event_invitation_links')->cascadeOnDelete();
            $table->char('visitor_hash', 64);
            $table->foreignId('viewer_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('account_invitation_id')->nullable()->constrained('account_invitations')->nullOnDelete();
            $table->unsignedBigInteger('merged_into_id')->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('registered_at')->nullable();
            $table->timestamp('identified_at')->nullable();
            $table->string('destination', 32)->nullable();
            $table->timestamps();
            $table->unique(['event_invitation_link_id', 'visitor_hash'], 'event_invitation_visit_key_unique');
            $table->unique(['event_invitation_link_id', 'viewer_user_id'], 'event_invitation_visit_viewer_unique');
            $table->index(['event_invitation_link_id', 'merged_into_id', 'id'], 'event_invitation_visit_history_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_invitation_link_visits');
    }
};
