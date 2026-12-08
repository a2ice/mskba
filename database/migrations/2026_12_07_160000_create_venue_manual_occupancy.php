<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('venue_manual_occupancy', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('venue_court_id')->constrained('venue_courts')->cascadeOnDelete();
            $table->date('date');
            $table->unsignedSmallInteger('start_minute');
            $table->unsignedSmallInteger('end_minute');
            $table->string('status', 16);
            $table->foreignId('observed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('observed_at');
            $table->index(['venue_court_id', 'date', 'start_minute'], 'venue_manual_occupancy_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('venue_manual_occupancy');
    }
};
