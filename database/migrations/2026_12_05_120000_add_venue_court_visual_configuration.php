<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('venue_courts', function (Blueprint $table): void {
            $table->decimal('ceiling_height_meters', 5, 2)->nullable();
            $table->string('marking_condition', 16)->nullable();
            $table->json('visual_settings')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('venue_courts', function (Blueprint $table): void {
            $table->dropColumn(['ceiling_height_meters', 'marking_condition', 'visual_settings']);
        });
    }
};
