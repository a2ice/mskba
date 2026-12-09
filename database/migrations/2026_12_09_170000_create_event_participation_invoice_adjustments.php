<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_participation_invoice_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('event_id')->constrained('events')->restrictOnDelete();
            $table->foreignId('payer_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('invoice_id')->constrained('event_participation_invoices')->restrictOnDelete();
            $table->foreignId('issued_by_actor_id')->constrained('actors')->restrictOnDelete();
            $table->foreignId('settled_by_actor_id')->nullable()->constrained('actors')->restrictOnDelete();
            $table->string('status', 20);
            $table->string('currency', 3);
            // Positive = extra payment, negative = refund. Neither is a wallet operation.
            $table->bigInteger('delta_minor');
            $table->unsignedBigInteger('target_minor');
            $table->json('calculation_snapshot');
            $table->text('settlement_note')->nullable();
            $table->timestampTz('issued_at');
            $table->timestampTz('settled_at')->nullable();
            $table->timestamps();
            $table->index(['event_id','payer_user_id','status'], 'event_invoice_adjustment_scope');
        });
    }

    public function down(): void
    {
        if (DB::table('event_participation_invoice_adjustments')->exists()) {
            throw new RuntimeException('Participation adjustment history must not be discarded.');
        }
        Schema::dropIfExists('event_participation_invoice_adjustments');
    }
};
