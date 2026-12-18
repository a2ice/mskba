<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('court_visits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('venue_court_id')->constrained('venue_courts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestampTz('entered_at', 3);
            $table->string('entry_type', 16);
            $table->timestampTz('exited_at', 3)->nullable();
            $table->string('exit_type', 16)->nullable();
            $table->jsonb('actions');
            $table->index(['venue_court_id', 'entered_at']);
            $table->index(['user_id', 'entered_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('court_visits');
    }
};
