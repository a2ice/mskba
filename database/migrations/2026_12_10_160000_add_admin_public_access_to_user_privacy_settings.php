<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_privacy_settings', function (Blueprint $table): void {
            $table->boolean('admin_public_access')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('user_privacy_settings', fn (Blueprint $table) => $table->dropColumn('admin_public_access'));
    }
};
