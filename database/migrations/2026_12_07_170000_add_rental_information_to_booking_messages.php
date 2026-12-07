<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('venue_booking_messages', function (Blueprint $table): void {
            $table->json('rental_information')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('venue_booking_messages', function (Blueprint $table): void {
            $table->dropColumn('rental_information');
        });
    }
};
