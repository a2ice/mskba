<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('venue_external_rental_claims', function (Blueprint $table): void {
            $table->foreignId('planned_event_id')->nullable()->unique()->constrained('events')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('venue_external_rental_claims', function (Blueprint $table): void {
            $table->dropUnique(['planned_event_id']);
            $table->dropConstrainedForeignId('planned_event_id');
        });
    }
};
