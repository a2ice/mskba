<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->unsignedBigInteger('venue_id')->nullable()->change();
            $table->boolean('draft_first')->default(false);
            $table->string('draft_visibility', 24)->nullable();
            $table->json('draft_telegram_chat_ids')->nullable();
            $table->json('draft_applied_sections')->nullable();
            $table->json('draft_rental_estimate')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('events')->whereNull('venue_id')->exists()) {
            throw new \RuntimeException('Resolve events without a venue before reversing the migration.');
        }

        Schema::table('events', function (Blueprint $table): void {
            $table->unsignedBigInteger('venue_id')->nullable(false)->change();
            $table->dropColumn(['draft_first', 'draft_visibility', 'draft_telegram_chat_ids', 'draft_applied_sections', 'draft_rental_estimate']);
        });
    }
};
