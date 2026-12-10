<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personal_tags', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('normalized_name', 100);
            $table->timestampsTz();

            $table->unique(['user_id', 'normalized_name']);
            $table->unique(['user_id', 'id']);
        });

        Schema::create('personal_notes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('entity_type', 64);
            $table->unsignedBigInteger('entity_id');
            $table->text('comment')->nullable();
            $table->timestampsTz();

            $table->unique(['user_id', 'entity_type', 'entity_id']);
            $table->unique(['user_id', 'id']);
        });

        Schema::create('personal_note_tag', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('personal_note_id');
            $table->unsignedBigInteger('personal_tag_id');

            $table->primary(['user_id', 'personal_note_id', 'personal_tag_id']);
            $table->index(['user_id', 'personal_tag_id', 'personal_note_id']);
            $table->foreign(['user_id', 'personal_note_id'], 'personal_note_tag_note_owner_fk')
                ->references(['user_id', 'id'])->on('personal_notes')->cascadeOnDelete();
            $table->foreign(['user_id', 'personal_tag_id'], 'personal_note_tag_tag_owner_fk')
                ->references(['user_id', 'id'])->on('personal_tags')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personal_note_tag');
        Schema::dropIfExists('personal_notes');
        Schema::dropIfExists('personal_tags');
    }
};
