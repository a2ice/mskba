<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_invitations', function (Blueprint $table): void {
            $table->foreignId('source_viewer_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->unique(['event_invitation_link_id', 'source_viewer_user_id'], 'event_invitation_link_viewer_unique');
        });
    }

    public function down(): void
    {
        Schema::table('account_invitations', function (Blueprint $table): void {
            $table->dropUnique('event_invitation_link_viewer_unique');
            $table->dropConstrainedForeignId('source_viewer_user_id');
        });
    }
};
