<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('virtual_court_shot_progress', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('three');
            $table->unsignedSmallInteger('mid');
            $table->unsignedSmallInteger('free_throw');
            $table->timestampsTz();
        });
        Schema::create('virtual_court_shot_attempts', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('attempt_id');
            $table->primary(['user_id', 'attempt_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('virtual_court_shot_attempts');
        Schema::dropIfExists('virtual_court_shot_progress');
    }
};
