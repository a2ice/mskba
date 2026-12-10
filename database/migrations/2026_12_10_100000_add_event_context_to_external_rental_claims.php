<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('venue_external_rental_claims', function (Blueprint $table): void {
            $table->json('planned_event_context')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('venue_external_rental_claims', function (Blueprint $table): void {
            $table->dropColumn('planned_event_context');
        });
    }
};
