<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_anonymization_file_cleanup', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->string('disk', 32);
            $table->string('path', 255);
            $table->timestamps();
            $table->unique(['disk', 'path'], 'anonymization_cleanup_file_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('user_anonymization_file_cleanup')->exists()) {
            throw new RuntimeException('Pending personal file cleanup must not be discarded.');
        }
        Schema::dropIfExists('user_anonymization_file_cleanup');
    }
};
