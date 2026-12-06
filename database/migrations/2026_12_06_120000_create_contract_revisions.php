<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contract_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contract_id')->constrained('contracts')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('state', 24);
            $table->string('origin', 24);
            $table->json('base_snapshot');
            $table->json('snapshot');
            $table->text('reason');
            $table->foreignId('proposed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('responded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('responded_at')->nullable();
            $table->timestamp('effective_at')->nullable();
            $table->timestamps();
            $table->unique(['contract_id', 'version']);
            $table->index(['contract_id', 'state']);
        });
    }

    public function down(): void
    {
        if (DB::table('contract_revisions')->exists()) {
            throw new \LogicException('Contract revision history cannot be discarded by rollback.');
        }
        Schema::dropIfExists('contract_revisions');
    }
};
