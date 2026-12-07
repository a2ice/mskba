<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('venue_external_rental_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('venue_booking_id')->unique()->constrained('venue_bookings')->restrictOnDelete();
            $table->uuid('record_key')->unique();
            $table->string('creation_hash', 64);
            $table->string('renter_kind', 16);
            $table->foreignId('renter_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('renter_label', 150)->nullable();
            $table->text('internal_note')->nullable();
            $table->unsignedBigInteger('agreed_amount_minor')->nullable();
            $table->string('currency', 3)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('venue_external_rental_records');
    }
};
