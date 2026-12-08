<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_conversation_messages', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('edge_id')->constrained('rental_conversation_edges')->cascadeOnDelete();
            $table->foreignId('author_actor_id')->constrained('actors')->restrictOnDelete();
            $table->uuid('client_id');
            $table->text('body');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['edge_id', 'author_actor_id', 'client_id'], 'rental_edge_message_client_unique');
            $table->index(['edge_id', 'id']);
        });
    }

    public function down(): void
    {
        if (DB::table('rental_conversation_messages')->exists()) {
            throw new \RuntimeException('Private rental conversation history must be preserved.');
        }
        Schema::dropIfExists('rental_conversation_messages');
    }
};
