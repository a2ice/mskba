<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_conversation_reads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('edge_id')->constrained('rental_conversation_edges')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('last_read_message_id')->constrained('rental_conversation_messages')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['edge_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_conversation_reads');
    }
};
