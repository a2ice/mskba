<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('venue_courts', function (Blueprint $table): void {
            $table->boolean('occupancy_evidence_required')->default(true);
        });

        // Existing calendars were sold under the previous availability
        // contract. Do not invent occupancy facts or revoke existing rentals.
        // Subsequent inserts use the database default (true).
        DB::table('venue_courts')->update(['occupancy_evidence_required' => false]);
    }

    public function down(): void
    {
        Schema::table('venue_courts', function (Blueprint $table): void {
            $table->dropColumn('occupancy_evidence_required');
        });
    }
};
