<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_duplicate_verifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_duplicate_id')->unique()->constrained('user_duplicates')->cascadeOnDelete();
            $table->foreignId('primary_user_id')->constrained('users');
            $table->foreignId('source_user_id')->constrained('users');
            $table->foreignId('requested_by_user_id')->constrained('users');
            $table->text('code')->nullable();
            $table->string('evidence_hash', 128)->nullable();
            $table->string('status', 20);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_duplicate_verifications');
    }
};
