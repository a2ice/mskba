<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_event_publications', function (Blueprint $table): void {
            $table->string('content_hash', 64)->nullable();
            $table->timestampTz('send_started_at')->nullable();
        });

        // Legacy failures may already have reached Telegram; do not resend blindly.
        DB::table('telegram_event_publications')->whereNull('message_id')
            ->where('status', 'failed')->update(['send_started_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('telegram_event_publications', function (Blueprint $table): void {
            $table->dropColumn(['content_hash', 'send_started_at']);
        });
    }
};
