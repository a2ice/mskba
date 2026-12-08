<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_participation_invoices', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('event_id')->constrained('events')->restrictOnDelete();
            $table->foreignId('payer_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('issued_by_actor_id')->constrained('actors')->restrictOnDelete();
            $table->foreignId('settled_by_actor_id')->nullable()->constrained('actors')->restrictOnDelete();
            $table->string('status', 20);
            $table->string('currency', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->string('event_title');
            $table->json('terms_snapshot');
            $table->string('settlement_basis', 30)->nullable();
            $table->text('settlement_note')->nullable();
            $table->timestampTz('issued_at');
            $table->timestampTz('settled_at')->nullable();
            $table->timestamps();
            $table->index(['event_id', 'payer_user_id', 'status'], 'event_participation_invoice_scope');
        });
    }

    public function down(): void
    {
        if (DB::table('event_participation_invoices')->exists()) {
            throw new RuntimeException('Participation invoice history must not be discarded.');
        }
        Schema::dropIfExists('event_participation_invoices');
    }
};
