<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('venue_manual_hours_overrides', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('venue_id')->constrained('venues')->cascadeOnDelete();
            $table->foreignId('venue_court_id')->nullable()->constrained('venue_courts')->cascadeOnDelete();
            $table->date('date');
            $table->unsignedSmallInteger('start_minute');
            $table->unsignedSmallInteger('end_minute');
            $table->boolean('is_open');
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['venue_id', 'venue_court_id', 'date'], 'venue_manual_hours_target_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('venue_manual_hours_overrides');
    }
};
