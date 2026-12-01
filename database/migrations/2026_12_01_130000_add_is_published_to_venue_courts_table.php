<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('venue_courts', function (Blueprint $table): void {
            $table->boolean('is_published')->default(true);
            $table->index(['venue_id', 'is_published']);
        });
    }

    public function down(): void
    {
        Schema::table('venue_courts', function (Blueprint $table): void {
            $table->dropIndex(['venue_id', 'is_published']);
            $table->dropColumn('is_published');
        });
    }
};
