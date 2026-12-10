<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('venue_integrations', function (Blueprint $table): void {
            // Preserve the existing import policy until the venue opts in.
            $table->boolean('preserve_manual_schedule')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('venue_integrations', function (Blueprint $table): void {
            $table->dropColumn('preserve_manual_schedule');
        });
    }
};
