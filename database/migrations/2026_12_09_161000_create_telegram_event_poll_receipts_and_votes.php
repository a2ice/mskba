<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_event_polls', function (Blueprint $table): void {
            $table->unsignedInteger('vote_epoch')->default(1);
            $table->timestampTz('last_vote_received_at')->nullable();
        });

        Schema::create('telegram_event_poll_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_poll_id')->constrained('telegram_event_polls')->cascadeOnDelete();
            $table->unsignedInteger('epoch');
            $table->unsignedBigInteger('update_id');
            $table->unsignedBigInteger('telegram_user_id');
            $table->unsignedTinyInteger('option_index')->nullable();
            $table->timestampTz('received_at');
            $table->unique(['event_poll_id', 'epoch', 'update_id'], 'tg_event_poll_receipt_unique');
        });

        Schema::create('telegram_event_poll_votes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_poll_id')->constrained('telegram_event_polls')->cascadeOnDelete();
            $table->unsignedBigInteger('telegram_user_id');
            $table->unsignedInteger('epoch');
            $table->unsignedBigInteger('update_id');
            $table->unsignedTinyInteger('option_index')->nullable();
            $table->timestampTz('received_at');
            $table->unique(['event_poll_id', 'telegram_user_id'], 'tg_event_poll_voter_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_event_poll_votes');
        Schema::dropIfExists('telegram_event_poll_receipts');

        Schema::table('telegram_event_polls', function (Blueprint $table): void {
            $table->dropColumn(['vote_epoch', 'last_vote_received_at']);
        });
    }
};
