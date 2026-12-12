<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_poll_identity_provisions', function (Blueprint $table): void {
            $table->foreignId('vote_id')->primary()->constrained('telegram_event_poll_votes')->cascadeOnDelete();
            $table->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_poll_identity_provisions');
    }
};
