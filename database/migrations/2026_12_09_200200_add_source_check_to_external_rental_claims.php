<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('venue_external_rental_claims', function (Blueprint $table): void {
            $table->foreignId('source_id')->nullable()->constrained('venue_integration_sources')->restrictOnDelete();
            $table->foreignId('source_snapshot_id')->nullable()->constrained('external_availability_snapshots')->restrictOnDelete();
            $table->string('source_check_state', 24)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('venue_external_rental_claims', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('source_snapshot_id');
            $table->dropConstrainedForeignId('source_id');
            $table->dropColumn('source_check_state');
        });
    }
};
