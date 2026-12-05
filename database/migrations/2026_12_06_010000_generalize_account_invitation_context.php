<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_invitations', function (Blueprint $table): void {
            // Existing records are venue administration invitations. Keep their
            // original contact, role, scope and token unchanged.
            $table->string('category', 24)->default('administrative');
            $table->string('purpose', 40)->default('venue_representation');
            $table->string('recipient_mode', 24)->default('fixed_contact');
            $table->foreignId('recipient_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('declined_at')->nullable();
            $table->foreignId('declined_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->index(['category', 'scope_type', 'scope_id'], 'invitation_category_context_idx');
            $table->index(['recipient_user_id', 'status'], 'invitation_recipient_status_idx');
        });

        Schema::table('account_invitations', function (Blueprint $table): void {
            $table->unsignedBigInteger('scope_id')->nullable()->change();
            $table->string('role', 48)->nullable()->change();
            $table->string('contact_type', 24)->nullable()->default('email')->change();
            $table->string('contact_value')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Do not discard a real non-legacy invitation or recipient response.
        if (DB::table('account_invitations')
            ->where(function ($query): void {
                $query->where('category', '!=', 'administrative')
                    ->orWhere('purpose', '!=', 'venue_representation')
                    ->orWhere('recipient_mode', '!=', 'fixed_contact')
                    ->orWhere('scope_type', '!=', 'venue')
                    ->orWhereNull('scope_id')->orWhereNull('role')
                    ->orWhereNull('contact_type')->orWhereNull('contact_value')
                    ->orWhereNotNull('recipient_user_id')
                    ->orWhereNotNull('declined_at')->orWhereNotNull('declined_by_user_id')
                    ->orWhereNotNull('accepted_at')
                    ->orWhere('status', 'declined');
            })->exists()) {
            throw new \LogicException('Cannot roll back persisted invitation lifecycle data.');
        }

        Schema::table('account_invitations', function (Blueprint $table): void {
            $table->unsignedBigInteger('scope_id')->nullable(false)->change();
            $table->string('role', 48)->nullable(false)->change();
            $table->string('contact_type', 24)->default('email')->nullable(false)->change();
            $table->string('contact_value')->nullable(false)->change();
        });
        Schema::table('account_invitations', function (Blueprint $table): void {
            $table->dropIndex('invitation_category_context_idx');
            $table->dropIndex('invitation_recipient_status_idx');
            $table->dropConstrainedForeignId('recipient_user_id');
            $table->dropConstrainedForeignId('declined_by_user_id');
            $table->dropColumn(['category', 'purpose', 'recipient_mode', 'accepted_at', 'declined_at']);
        });
    }
};
