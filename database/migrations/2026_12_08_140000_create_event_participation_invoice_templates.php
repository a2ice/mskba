<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_participation_invoice_templates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_user_id')->constrained('users')->restrictOnDelete();
            $table->string('name', 120);
            $table->string('title', 190);
            $table->text('description');
            $table->text('payment_instructions')->nullable();
            $table->timestamps();
            $table->unique(['owner_user_id', 'name'], 'event_invoice_template_owner_name');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('event_participation_invoice_templates')->exists()) {
            throw new RuntimeException('Saved invoice templates must not be discarded.');
        }
        Schema::dropIfExists('event_participation_invoice_templates');
    }
};
