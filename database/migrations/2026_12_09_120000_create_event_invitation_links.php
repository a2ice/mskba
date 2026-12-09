<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_invitation_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('organizer_user_id')->constrained('users')->restrictOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->text('token_ciphertext');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['event_id', 'created_by_user_id']);
        });
        Schema::table('account_invitations', function (Blueprint $table): void {
            $table->timestamp('expires_at')->nullable()->change();
            $table->text('token_ciphertext')->nullable();
            $table->foreignId('event_invitation_link_id')->nullable()->constrained('event_invitation_links')->restrictOnDelete();
            $table->char('source_visitor_hash', 64)->nullable();
            $table->unique(['event_invitation_link_id', 'source_visitor_hash'], 'event_invitation_link_visitor_unique');
        });
    }

    public function down(): void
    {
        // Old schema requires an expiry. Fail closed rather than extending an unlimited link.
        DB::table('account_invitations')->whereNull('expires_at')->update(['expires_at' => now()->subSecond()]);
        Schema::table('account_invitations', function (Blueprint $table): void {
            $table->dropUnique('event_invitation_link_visitor_unique');
            $table->dropConstrainedForeignId('event_invitation_link_id');
            $table->dropColumn(['token_ciphertext', 'source_visitor_hash']);
            $table->timestamp('expires_at')->nullable(false)->change();
        });
        Schema::dropIfExists('event_invitation_links');
    }
};
