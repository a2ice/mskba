<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['telegram_accounts', 'vk_accounts'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->timestamp('identity_merged_at')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['telegram_accounts', 'vk_accounts'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('identity_merged_at'));
        }
    }
};
