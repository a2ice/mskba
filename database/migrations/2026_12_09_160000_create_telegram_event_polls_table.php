<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_event_publications', function (Blueprint $table): void {
            $table->string('mode', 32)->default('card');
        });

        Schema::create('telegram_event_polls', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('publication_id')->constrained('telegram_event_publications')->cascadeOnDelete();
            $table->unsignedInteger('generation');
            $table->string('bot_id', 32);
            $table->string('poll_id', 128)->nullable()->unique();
            $table->unsignedBigInteger('message_id')->nullable();
            $table->string('status', 32)->default('pending');
            $table->timestampTz('send_started_at')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique(['publication_id', 'generation'], 'telegram_event_poll_generation_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_event_polls');
        Schema::table('telegram_event_publications', function (Blueprint $table): void {
            $table->dropColumn('mode');
        });
    }
};
